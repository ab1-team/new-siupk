<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Savings\Services\SavingsModuleManager;
use App\Http\Requests\Admin\UpdateTenantRequest;
use App\Http\Requests\StoreTenantRequest;
use App\Models\Platform\Plan;
use App\Models\Platform\Tenant;
use App\Models\User;
use App\Services\Admin\AuditLogger;
use App\Services\Admin\TenantUserService;
use App\Services\Billing\SubscriptionService;
use App\Services\RegionalCodeApi;
use App\Services\TenantRegistrationService;
use App\Tenancy\Services\PublicSiteResolver;
use App\Tenancy\Services\TenantPurgeService;
use App\Tenancy\Services\TenantRegistrySynchronizer;
use App\Tenancy\Services\TenantWorkbench;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class TenantController
{
    public function __construct(
        private readonly TenantWorkbench $workbench,
        private readonly SavingsModuleManager $savingsModules,
    ) {}

    public function index(Request $request): Response
    {
        $search = trim((string) $request->query('search', ''));
        $perPage = $this->perPage($request->query('per_page'));
        $sort = in_array($request->query('sort'), ['name', 'code', 'status', 'provisioned_at'], true)
            ? (string) $request->query('sort')
            : 'row_id';
        $direction = $request->query('direction') === 'asc' ? 'asc' : 'desc';

        $tenants = Tenant::query()
            ->with(['placement.shard:row_id,code,name', 'activeSubscription.plan:row_id,code,name'])
            ->withCount('memberships')
            ->when($search !== '', fn ($q) => $q->where(fn ($inner) => $inner
                ->where('name', 'like', "%{$search}%")
                ->orWhere('code', 'like', "%{$search}%")
                ->orWhere('district_code', 'like', "%{$search}%")))
            ->orderBy($sort, $direction)
            ->paginate($perPage)
            ->withQueryString()
            ->through(fn (Tenant $tenant): array => [
                'row_id' => $tenant->row_id,
                'code' => $tenant->code,
                'name' => $tenant->name,
                'district_code' => $tenant->district_code,
                'map_latitude' => $tenant->map_latitude ? (float) $tenant->map_latitude : null,
                'map_longitude' => $tenant->map_longitude ? (float) $tenant->map_longitude : null,
                'map_zoom' => $tenant->map_zoom ? (int) $tenant->map_zoom : null,
                'status' => $tenant->status,
                'provisioned_at' => $tenant->provisioned_at?->toDateTimeString(),
                'memberships_count' => $tenant->memberships_count,
                'shard' => $tenant->placement?->shard?->only(['code', 'name']),
                'plan' => $tenant->activeSubscription?->plan?->only(['code', 'name']),
                'custom_domains' => array_values(array_filter(is_array($tenant->metadata) ? ($tenant->metadata['domains'] ?? ($tenant->metadata['domain'] ?? [])) : [])),
            ]);

        return Inertia::render('Admin/Tenants/Index', compact('tenants', 'search', 'perPage', 'sort', 'direction'));
    }

    public function create(): Response
    {
        $roles = collect(config('permissions.roles', []))
            ->map(fn ($definition, $code): array => [
                'code' => (string) $code,
                'name' => (string) ($definition['name'] ?? $code),
            ])
            ->values()
            ->all();

        $configuredPassword = trim((string) config('tenancy.seed_users.password', ''));

        return Inertia::render('Admin/Tenants/Create', [
            'seedRoles' => $roles,
            'seedPassword' => (bool) config('tenancy.seed_users.enabled', true) && $configuredPassword !== ''
                ? $configuredPassword
                : null,
        ]);
    }

    public function store(StoreTenantRequest $request, TenantRegistrationService $registration, AuditLogger $audit): RedirectResponse
    {
        try {
            $result = $registration->register($request->validated());
        } catch (\Throwable $exception) {
            report($exception);

            $detail = config('app.debug')
                ? ' Detail: '.$exception->getMessage()
                : '';

            return back()
                ->withInput($request->except('password'))
                ->with('error', 'Pendaftaran tenant gagal dan seluruh perubahan sudah dibatalkan.'.$detail);
        }

        $tenant = $result['tenant'];

        $audit->record(
            'tenant.create',
            $tenant,
            Tenant::class,
            $tenant->row_id,
            "Tenant [{$tenant->code}] didaftarkan.",
            ['name' => $tenant->name],
        );

        $userCount = User::query()->where('tenant_id', $tenant->row_id)->count();
        $credentialsHint = '';
        if ((bool) config('tenancy.seed_users.enabled', true) && $userCount > 0) {
            $credentialsHint = $result['login_password'] !== null
                ? sprintf(
                    ' %d akun login otomatis dibuat (username: %s.{role}, password awal: %s).',
                    $userCount,
                    $tenant->code,
                    $result['login_password'],
                )
                : sprintf(
                    ' %d akun login otomatis sudah tersedia (username: %s.{role}); password tidak diubah.',
                    $userCount,
                    $tenant->code,
                );
        }

        return to_route('admin.tenants.show', $tenant)
            ->with('success', "Tenant [{$tenant->name}] berhasil didaftarkan.{$credentialsHint}");
    }

    public function show(Tenant $tenant): Response
    {
        $tenant->load([
            'placement.shard:row_id,code,name,driver,host,port,database_name,credential_reference',
            'activeSubscription.plan',
            'subscriptions' => fn ($q) => $q->with('plan:row_id,code,name')->latest('row_id')->limit(5),
        ]);

        $users = User::query()
            ->where('tenant_id', $tenant->row_id)
            ->orderBy('name')
            ->limit(50)
            ->get(['row_id', 'name', 'username', 'email', 'status', 'last_login_at']);

        $roleMap = [];
        try {
            $roleMap = app(TenantUserService::class)->rolesForMany(
                $tenant,
                $users->pluck('row_id')->map(fn ($id): int => (int) $id)->all(),
            );
        } catch (\Throwable $exception) {
            report($exception);
        }

        $users = $users->map(fn (User $user): array => [
            ...$user->only(['row_id', 'name', 'username', 'email', 'status', 'last_login_at']),
            'roles' => $roleMap[(int) $user->row_id] ?? [],
            'role' => $roleMap[(int) $user->row_id][0] ?? null,
        ]);

        $invoices = $tenant->invoices()
            ->latest('row_id')
            ->limit(8)
            ->get(['row_id', 'number', 'status', 'amount', 'amount_paid', 'due_at', 'currency']);

        $metadata = is_array($tenant->metadata) ? $tenant->metadata : [];
        $domains = $metadata['domains'] ?? ($metadata['domain'] ?? []);
        $domains = is_array($domains) ? $domains : (trim((string) $domains) !== '' ? [$domains] : []);

        $modules = $this->savingsModuleStatus($tenant);

        return Inertia::render('Admin/Tenants/Show', [
            'tenant' => [
                'row_id' => $tenant->row_id,
                'public_id' => $tenant->public_id,
                'code' => $tenant->code,
                'name' => $tenant->name,
                'district_code' => $tenant->district_code,
                'map_latitude' => $tenant->map_latitude ? (float) $tenant->map_latitude : null,
                'map_longitude' => $tenant->map_longitude ? (float) $tenant->map_longitude : null,
                'map_zoom' => $tenant->map_zoom ? (int) $tenant->map_zoom : null,
                'status' => $tenant->status,
                'timezone' => $tenant->timezone,
                'custom_domains' => array_values(array_filter($domains)),
                'provisioned_at' => $tenant->provisioned_at?->toDateTimeString(),
                'suspended_at' => $tenant->suspended_at?->toDateTimeString(),
                'placement' => $tenant->placement ? [
                    'status' => $tenant->placement->status,
                    'shard' => $tenant->placement->shard?->only(['code', 'name', 'database_name']),
                ] : null,
                'active_subscription' => $tenant->activeSubscription ? [
                    'row_id' => $tenant->activeSubscription->row_id,
                    'status' => $tenant->activeSubscription->status,
                    'starts_at' => $tenant->activeSubscription->starts_at?->toDateString(),
                    'ends_at' => $tenant->activeSubscription->ends_at?->toDateString(),
                    'plan' => $tenant->activeSubscription->plan?->only(['row_id', 'code', 'name', 'price_amount', 'billing_period', 'currency']),
                ] : null,
            ],
            'users' => $users,
            'invoices' => $invoices,
            'plans' => Plan::query()->where('is_active', true)->orderBy('name')->get(['row_id', 'code', 'name', 'price_amount', 'billing_period', 'currency']),
            'modules' => $modules,
        ]);
    }

    public function edit(Tenant $tenant): Response
    {
        $metadata = is_array($tenant->metadata) ? $tenant->metadata : [];
        $domains = $metadata['domains'] ?? ($metadata['domain'] ?? []);
        $domains = is_array($domains) ? $domains : (trim((string) $domains) !== '' ? [$domains] : []);

        return Inertia::render('Admin/Tenants/Edit', [
            'tenant' => [
                ...$tenant->only(['row_id', 'code', 'name', 'district_code', 'status', 'timezone', 'map_latitude', 'map_longitude', 'map_zoom']),
                'custom_domains' => array_values(array_filter($domains)),
            ],
        ]);
    }

    public function update(UpdateTenantRequest $request, Tenant $tenant): RedirectResponse
    {
        $data = $request->validated();
        $oldDistrict = (string) $tenant->district_code;
        $newDistrict = isset($data['district_code']) && is_string($data['district_code']) ? $data['district_code'] : null;
        $newLat = isset($data['map_latitude']) && $data['map_latitude'] !== '' && $data['map_latitude'] !== null ? (float) $data['map_latitude'] : null;
        $newLng = isset($data['map_longitude']) && $data['map_longitude'] !== '' && $data['map_longitude'] !== null ? (float) $data['map_longitude'] : null;
        $newZoom = isset($data['map_zoom']) && $data['map_zoom'] !== '' && $data['map_zoom'] !== null ? (int) $data['map_zoom'] : null;

        // Simpan nama provinsi/kabupaten agar laporan (mis. Profil OJK) tidak
        // bergantung pada kolom yang belum terisi. Kode wilayah tetap menjadi
        // sumber utama; nama hanya disimpan sebagai cache tampilan.
        $newProvinceCode = isset($data['province_code']) && is_string($data['province_code']) && $data['province_code'] !== ''
            ? $data['province_code']
            : ($newDistrict !== null ? substr($newDistrict, 0, 2) : $tenant->province_code);
        $newRegencyCode = isset($data['regency_code']) && is_string($data['regency_code']) && $data['regency_code'] !== ''
            ? $data['regency_code']
            : ($newDistrict !== null ? substr($newDistrict, 0, 4) : $tenant->regency_code);
        $newProvinceName = $tenant->province_name;
        $newRegencyName = $tenant->regency_name;

        try {
            $regional = app(RegionalCodeApi::class);
            if (is_string($newProvinceCode) && $newProvinceCode !== '') {
                $province = collect($regional->provinces())->firstWhere('code', $newProvinceCode);
                if (is_array($province) && isset($province['name'])) {
                    $newProvinceName = (string) $province['name'];
                }
            }
            if (is_string($newRegencyCode) && $newRegencyCode !== '' && is_string($newProvinceCode) && $newProvinceCode !== '') {
                $regency = collect($regional->regencies($newProvinceCode))->firstWhere('code', $newRegencyCode);
                if (is_array($regency) && isset($regency['name'])) {
                    $newRegencyName = (string) $regency['name'];
                }
            }
        } catch (\Throwable $e) {
            report($e);
        }

        $rawDomains = (array) ($data['custom_domains'] ?? []);
        $cleanDomains = [];
        foreach ($rawDomains as $d) {
            if (! is_string($d)) {
                continue;
            }
            $c = strtolower(trim($d));
            $c = preg_replace('#^https?://#', '', $c);
            $c = trim((string) explode('/', $c)[0]);
            $c = trim((string) explode(':', $c)[0]);
            if ($c !== '' && ! in_array($c, $cleanDomains, true)) {
                $cleanDomains[] = $c;
            }
        }

        $metadata = is_array($tenant->metadata) ? $tenant->metadata : [];
        $metadata['domains'] = $cleanDomains;
        unset($metadata['domain']);

        $changes = AuditLogger::diff(
            ['name' => $tenant->name, 'province_code' => $tenant->province_code, 'province_name' => $tenant->province_name, 'regency_code' => $tenant->regency_code, 'regency_name' => $tenant->regency_name, 'district_code' => $tenant->district_code, 'map_latitude' => $tenant->map_latitude, 'map_longitude' => $tenant->map_longitude, 'map_zoom' => $tenant->map_zoom, 'status' => $tenant->status, 'timezone' => $tenant->timezone],
            ['name' => $data['name'], 'province_code' => $newProvinceCode, 'province_name' => $newProvinceName, 'regency_code' => $newRegencyCode, 'regency_name' => $newRegencyName, 'district_code' => $newDistrict, 'map_latitude' => $newLat, 'map_longitude' => $newLng, 'map_zoom' => $newZoom, 'status' => $data['status'], 'timezone' => $data['timezone'] ?? $tenant->timezone],
        );

        $domainsChanged = $metadata['domains'] !== (is_array($tenant->metadata) ? ($tenant->metadata['domains'] ?? []) : []);
        $statusChanged = $data['status'] !== $tenant->status;

        $tenant->forceFill([
            'name' => $data['name'],
            'province_code' => $newProvinceCode,
            'province_name' => $newProvinceName,
            'regency_code' => $newRegencyCode,
            'regency_name' => $newRegencyName,
            'district_code' => $newDistrict,
            'map_latitude' => $newLat,
            'map_longitude' => $newLng,
            'map_zoom' => $newZoom,
            'status' => $data['status'],
            'timezone' => $data['timezone'] ?? $tenant->timezone,
            'suspended_at' => $data['status'] === 'suspended' ? ($tenant->suspended_at ?? now()) : null,
            'metadata' => $metadata,
        ])->save();

        if ($domainsChanged || $statusChanged) {
            app(PublicSiteResolver::class)->flush();
        }

        app(AuditLogger::class)->record(
            'tenant.update',
            $tenant,
            Tenant::class,
            $tenant->row_id,
            "Tenant [{$tenant->code}] diperbarui.",
            ['changes' => $changes],
        );

        try {
            app(TenantRegistrySynchronizer::class)->sync($tenant);
        } catch (\Throwable $e) {
            report($e);
        }

        if ($newDistrict !== null && $newDistrict !== $oldDistrict) {
            try {
                app(TenantRegistrationService::class)->repair($tenant);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return to_route('admin.tenants.show', $tenant)->with('success', 'Tenant diperbarui.');
    }

    public function suspend(Tenant $tenant, AuditLogger $audit): RedirectResponse
    {
        $tenant->forceFill(['status' => 'suspended', 'suspended_at' => now()])->save();

        app(PublicSiteResolver::class)->flush();

        $audit->record('tenant.suspend', $tenant, Tenant::class, $tenant->row_id, "Tenant [{$tenant->code}] ditangguhkan.");

        return back()->with('success', 'Tenant ditangguhkan.');
    }

    public function activate(Tenant $tenant, AuditLogger $audit): RedirectResponse
    {
        $tenant->forceFill(['status' => 'active', 'suspended_at' => null])->save();

        app(PublicSiteResolver::class)->flush();

        $audit->record('tenant.activate', $tenant, Tenant::class, $tenant->row_id, "Tenant [{$tenant->code}] diaktifkan kembali.");

        return back()->with('success', 'Tenant diaktifkan.');
    }

    public function repair(Tenant $tenant, TenantRegistrationService $registration): RedirectResponse
    {
        $result = $registration->repair($tenant);
        $coa = $result['coa'];

        return back()->with(
            'success',
            "Provision dilengkapi: COA +{$coa['inserted']} (skip {$coa['skipped']}), fiscal +{$result['fiscal_created']}, akun login {$result['login_accounts']}."
        );
    }

    /**
     * Hapus permanen tenant beserta seluruh data platform dan shard.
     *
     * Konfirmasi wajib mengetik kode tenant persis, sehingga aksi destruktif
     * tidak bisa terjadi karena salah klik (termasuk oleh agen/AI penguji).
     */
    public function purge(Request $request, Tenant $tenant, TenantPurgeService $purger, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate([
            'confirm_code' => ['required', 'string', 'max:100'],
        ]);

        if (! hash_equals((string) $tenant->code, (string) $data['confirm_code'])) {
            throw ValidationException::withMessages([
                'confirm_code' => 'Ketik kode tenant persis seperti yang ditampilkan untuk mengonfirmasi penghapusan.',
            ]);
        }

        $summary = $purger->purge($tenant);

        $audit->record(
            'tenant.purge',
            null,
            Tenant::class,
            $summary['tenant_id'],
            "Tenant [{$summary['tenant_code']}] dihapus permanen beserta seluruh data.",
            $summary,
        );

        return to_route('admin.tenants.index')->with(
            'success',
            sprintf(
                'Tenant "%s" dihapus permanen (%d baris data shard, %d tabel modul, %d baris platform).',
                $summary['tenant_name'],
                array_sum($summary['shard']),
                count($summary['dropped_tables']),
                array_sum($summary['platform']),
            ),
        );
    }

    public function assignSubscription(Request $request, Tenant $tenant, SubscriptionService $subscriptions, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate([
            'plan_id' => ['required', 'integer', Rule::exists('plans', 'row_id')->where('is_active', true)],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'status' => ['nullable', Rule::in(['active', 'trialing'])],
        ]);

        $plan = Plan::query()->findOrFail($data['plan_id']);
        $subscription = $subscriptions->assign($tenant, $plan, $data);

        $audit->record(
            'tenant.subscription.assign',
            $tenant,
            Plan::class,
            $plan->row_id,
            "Plan [{$plan->name}] ditetapkan untuk tenant [{$tenant->code}].",
            ['plan_code' => $plan->code, ...$data],
        );

        return back()->with('success', 'Langganan ditetapkan.');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function savingsModuleStatus(Tenant $tenant): ?array
    {
        try {
            return $this->workbench->run(
                $tenant,
                fn (Tenant $model): array => $this->savingsModules->status((int) $model->row_id),
            );
        } catch (\Throwable $exception) {
            report($exception);

            return null;
        }
    }

    private function perPage(mixed $value): int
    {
        $perPage = (int) $value;

        return in_array($perPage, [15, 30, 50, 100], true) ? $perPage : 15;
    }
}
