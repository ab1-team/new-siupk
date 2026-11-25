<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Access\Services\PermissionChecker;
use App\Domain\Savings\Services\SavingsModuleManager;
use App\Models\Platform\DatabaseShard;
use App\Models\Platform\Tenant;
use App\Models\Platform\TenantPlacement;
use App\Tenancy\Services\DefaultChartOfAccountsProvisioner;
use App\Tenancy\Services\FiscalPeriodProvisioner;
use App\Tenancy\Services\ShardConnectionManager;
use App\Tenancy\Services\TenantGroupMasterDataProvisioner;
use App\Tenancy\Services\TenantLoanProductProvisioner;
use App\Tenancy\Services\TenantLoginAccountProvisioner;
use App\Tenancy\Services\TenantPurgeService;
use App\Tenancy\Services\TenantRegistrySynchronizer;
use App\Tenancy\Services\TenantVillageProvisioner;
use App\Tenancy\Services\TenantWorkbench;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final readonly class TenantRegistrationService
{
    public function __construct(
        private ShardConnectionManager $connections,
        private TenantRegistrySynchronizer $registry,
        private TenantVillageProvisioner $villages,
        private TenantGroupMasterDataProvisioner $groupMasterData,
        private TenantLoanProductProvisioner $loanProducts,
        private DefaultChartOfAccountsProvisioner $coa,
        private FiscalPeriodProvisioner $fiscalPeriods,
        private PermissionChecker $permissions,
        private TenantLoginAccountProvisioner $loginAccounts,
        private TenantContext $context,
        private TenantWorkbench $workbench,
        private SavingsModuleManager $savingsModules,
        private TenantPurgeService $purger,
    ) {}

    /**
     * @return array{tenant: Tenant, login_password: ?string}
     */
    public function register(array $data): array
    {
        $initialPassword = null;
        [$tenant, $placement, $shard] = DB::connection('platform')->transaction(function () use ($data): array {
            $shard = DatabaseShard::query()->where('status', 'active')->orderBy('row_id')->firstOrFail();
            $tenant = Tenant::query()->create([
                'public_id' => (string) Str::ulid(),
                'code' => $this->tenantCode($data['name'], $data['code'] ?? null),
                'name' => $data['name'],
                'district_code' => $data['district_code'],
                'map_latitude' => $data['map_latitude'] ?? null,
                'map_longitude' => $data['map_longitude'] ?? null,
                'map_zoom' => $data['map_zoom'] ?? null,
                'status' => 'provisioning',
                'timezone' => 'Asia/Jakarta',
            ]);
            $placement = TenantPlacement::query()->create([
                'tenant_id' => $tenant->row_id,
                'shard_id' => $shard->row_id,
                'status' => 'active',
                'placed_at' => now(),
            ]);

            return [$tenant, $placement, $shard];
        });

        try {
            $this->connections->connect($shard);
            $this->registry->sync($tenant);
            $this->context->initialize($tenant, $placement, $shard);

            $this->groupMasterData->ensureDefaults();
            $this->villages->provision($tenant);
            $this->loanProducts->ensureDefaults();
            $this->coa->ensureDefaults();
            $this->fiscalPeriods->ensureDefaults(1);
            $this->permissions->ensureSystemRoles();

            // One login account per role: the tenant is ready to use without
            // manually entering a first user when it is registered.
            $accounts = $this->loginAccounts->ensureDefaults($tenant);
            foreach ($accounts as $account) {
                if (! empty($account['initial_password'])) {
                    $initialPassword = (string) $account['initial_password'];
                    break;
                }
            }

            // Modul simpanan opsional: tabel dibuat hanya jika lokasi memilih
            // untuk memakai simpanan saat pendaftaran.
            if ((bool) ($data['with_simpanan'] ?? false)) {
                $this->savingsModules->enable((int) $tenant->row_id);
            }

            $tenant->forceFill(['status' => 'active', 'provisioned_at' => now()])->save();
            $this->registry->sync($tenant);

            return [
                'tenant' => $tenant->fresh(),
                'login_password' => $initialPassword,
            ];
        } catch (\Throwable $exception) {
            // Jangan tinggalkan tenant setengah jadi: baris platform, placement,
            // data shard, dan registry harus dibersihkan agar kode tenant bisa
            // dipakai ulang tanpa "Duplicate entry" pada registry.
            try {
                $this->purger->purge($tenant);
            } catch (\Throwable $cleanupError) {
                report($cleanupError);
                $tenant->forceFill(['status' => 'provisioning_failed'])->saveQuietly();
            }

            throw new RuntimeException(
                'Tenant provisioning failed: '.($exception->getMessage() !== '' ? $exception->getMessage() : 'unknown error'),
                previous: $exception,
            );
        } finally {
            $this->context->clear();
            $this->connections->disconnect();
        }
    }

    /**
     * Re-run idempotent provision steps for an existing tenant (repair).
     *
     * @return array{coa: array, fiscal_created: int, roles: bool, login_accounts: int}
     */
    public function repair(Tenant $tenant): array
    {
        $tenant->loadMissing('placement.shard');
        $shard = $tenant->placement?->shard;
        if ($shard !== null) {
            Artisan::call('tenancy:migrate-shards', [
                '--shard' => $shard->code,
                '--force' => true,
            ]);
        }

        return $this->workbench->run($tenant, function () use ($tenant): array {
            $this->registry->sync($tenant);
            $this->groupMasterData->ensureDefaults();
            $this->villages->provision($tenant);
            $this->loanProducts->ensureDefaults();
            $coa = $this->coa->ensureDefaults();
            $fiscal = $this->fiscalPeriods->ensureDefaults(1);
            $this->permissions->ensureSystemRoles();
            $loginAccounts = $this->loginAccounts->ensureDefaults($tenant);

            try {
                if (file_exists(base_path('vendor/enpii/assistant/database/migrations'))) {
                    Artisan::call('migrate', [
                        '--database' => 'rag',
                        '--path' => 'vendor/enpii/assistant/database/migrations',
                        '--force' => true,
                    ]);
                }
            } catch (\Throwable) {
                // Ignore RAG postgres connection errors if RAG DB disabled
            }

            return [
                'coa' => $coa,
                'fiscal_created' => $fiscal,
                'roles' => true,
                'login_accounts' => count($loginAccounts),
            ];
        });
    }

    private function tenantCode(string $name, ?string $preferred = null): string
    {
        $base = Str::slug((string) $preferred) ?: (Str::slug($name) ?: 'tenant');
        $code = $base;

        for ($suffix = 2; Tenant::query()->where('code', $code)->exists(); $suffix++) {
            $code = $base.'-'.$suffix;
        }

        return $code;
    }
}
