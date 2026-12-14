<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Billing\Services\SubscriptionGateService;
use App\Http\Requests\LoginRequest;
use App\Models\Platform\Tenant;
use App\Models\User;
use App\Services\Identity\IdentityAuthorityClient;
use App\Services\Identity\IdentityAuthorityUnavailable;
use App\Tenancy\Services\PlatformHostResolver;
use App\Tenancy\Services\PublicSiteResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class AuthController
{
    public function __construct(
        private readonly PlatformHostResolver $platformHosts,
        private readonly PublicSiteResolver $publicSites,
        private readonly SubscriptionGateService $subscriptionGate,
        private readonly IdentityAuthorityClient $identityAuthority,
    ) {}

    public function showLogin(Request $request): Response|RedirectResponse
    {
        if (Auth::check()) {
            $user = Auth::user();
            if ($user?->is_superadmin === true) {
                return redirect()->route('admin.dashboard');
            }
            if ($user?->isRegencyUser()) {
                return redirect()->route('regency.dashboard');
            }

            return redirect()->route('dashboard');
        }

        // Domain yang bukan domain pusat dan tidak lagi dimiliki tenant aktif
        // (mis. tenant sudah dihapus/diganti) tidak boleh menampilkan form login.
        // Tanpa ini, domain tenant yang sudah dihapus tetap membalas HTTP 200.
        $host = $request->getHost();
        if (! $this->platformHosts->isPlatformHost($host) && $this->publicSites->resolve($host) === null) {
            abort(404, 'Domain ini tidak terhubung ke tenant yang aktif.');
        }

        return Inertia::render('Auth/Login', [
            'centralLogin' => $this->platformHosts->isEnforcedPlatformHost($host),
        ]);
    }

    public function login(LoginRequest $request): RedirectResponse
    {
        $identifier = (string) $request->validated('identifier');
        $password = (string) $request->validated('password');
        $remember = (bool) $request->boolean('remember');
        $throttleKey = 'login:'.Str::transliterate(Str::lower($identifier)).'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $seconds = RateLimiter::availableIn($throttleKey);

            throw ValidationException::withMessages([
                'identifier' => "Terlalu banyak percobaan masuk. Silakan coba lagi dalam {$seconds} detik.",
            ]);
        }

        $user = User::query()
            ->where(function ($query) use ($identifier): void {
                $query->where('username', $identifier)
                    ->orWhere('email', $identifier);
            })
            ->where('status', 'active')
            ->first();

        if ($user === null) {
            RateLimiter::hit($throttleKey, 60);

            throw ValidationException::withMessages([
                'identifier' => 'Kredensial yang diberikan tidak valid.',
            ]);
        }

        $authorityDecision = 'local';

        if (! $user->is_superadmin && trim((string) $user->email) !== '' && $this->identityAuthority->isConfigured()) {
            try {
                $authorityPayload = $this->identityAuthority->verify((string) $user->email, $password);
                if ($authorityPayload === null) {
                    RateLimiter::hit($throttleKey, 60);

                    throw ValidationException::withMessages([
                        'identifier' => 'Kredensial yang diberikan tidak valid.',
                    ]);
                }

                $authorityPublicId = $authorityPayload['user']['public_id'] ?? null;
                if (is_string($authorityPublicId) && $authorityPublicId !== '' && $user->identity_public_id === null) {
                    $user->forceFill(['identity_public_id' => $authorityPublicId])->save();
                }

                $authorityDecision = 'authority';
            } catch (IdentityAuthorityUnavailable) {
                Log::warning('identity authority unavailable, fallback local hash');
            }
        }

        if ($authorityDecision === 'local' && ! Hash::check($password, (string) $user->password)) {
            RateLimiter::hit($throttleKey, 60);

            throw ValidationException::withMessages([
                'identifier' => 'Kredensial yang diberikan tidak valid.',
            ]);
        }

        RateLimiter::clear($throttleKey);

        // Domain pusat hanya untuk akun pusat. Akun tenant harus login lewat
        // domain tenant masing-masing agar tidak tercampur dengan panel pusat.
        if ($this->platformHosts->isEnforcedPlatformHost($request->getHost()) && $this->isTenantScopedUser($user)) {
            $domain = $this->tenantLoginDomain($user);

            throw ValidationException::withMessages([
                'identifier' => $domain !== null
                    ? "Akun ini adalah akun tenant. Silakan login melalui domain tenant: {$domain}."
                    : 'Akun ini adalah akun tenant. Silakan login melalui domain tenant yang terdaftar, bukan domain pusat.',
            ]);
        }

        if ($user->tenant_id === null && ! $user->is_superadmin && ! $user->isRegencyUser()) {
            $membership = $user->memberships()->where('status', 'active')->first();
            $user->forceFill(['tenant_id' => $membership?->tenant_id])->save();
        }

        $user->forceFill(['last_login_at' => now()])->save();
        Auth::login($user, $remember);

        if ($authorityDecision === 'local') {
            Auth::logoutOtherDevices($password);
        }

        $request->session()->regenerate();

        $request->session()->flash('success', 'Login berhasil. Selamat datang kembali.');

        $guard = Auth::guard();
        $passwordHash = $user->fresh()?->getAuthPassword();
        if ($passwordHash !== null) {
            if (method_exists($guard, 'hashPasswordForCookie')) {
                $passwordHash = $guard->hashPasswordForCookie($passwordHash);
            }
            $request->session()->put('password_hash_'.Auth::getDefaultDriver(), $passwordHash);
        }

        // Superadmin always lands on platform admin ? ignore intended(/admin)
        // left by a prior guest hit (would 403 non-superadmin, confuse superadmin flows).
        if ($user->is_superadmin === true) {
            $request->session()->forget('url.intended');

            return redirect()->route('admin.dashboard');
        }

        if ($user->isRegencyUser()) {
            $request->session()->forget('url.intended');

            return redirect()->route('regency.dashboard');
        }

        $billingRedirect = $this->blockedBillingRedirect($user);
        if ($billingRedirect !== null) {
            $request->session()->forget('url.intended');

            return $billingRedirect;
        }

        $intended = $request->session()->pull('url.intended');
        if (is_string($intended)) {
            $path = parse_url($intended, PHP_URL_PATH);
            $path = is_string($path) ? rtrim($path, '/') : '';

            // An intended URL pointing at the public home page or the login
            // form itself is not a useful post-login destination. Without
            // this guard a stale `url.intended` of "http://tenant" leaves
            // users on the public landing page instead of the dashboard.
            if (
                $path === ''
                || $path === '/login'
                || str_starts_with($path, '/login/')
                || str_contains($path, '/admin')
                || str_contains($path, '/regency')
            ) {
                $intended = null;
            } elseif ($request->isSecure() || $request->header('X-Forwarded-Proto') === 'https' || str_starts_with((string) config('app.url'), 'https://')) {
                $intended = preg_replace('/^http:/i', 'https:', $intended);
            }
        }

        return redirect()->to($intended ?: route('dashboard'));
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $request->session()->flash('success', 'Anda telah berhasil keluar.');

        return redirect()->route('login');
    }

    private function blockedBillingRedirect(User $user): ?RedirectResponse
    {
        $tenant = $this->tenantForUser($user);
        if ($tenant === null) {
            return null;
        }

        $gate = $this->subscriptionGate->check((int) $tenant->row_id);
        if ($gate['blocked'] !== true) {
            return null;
        }

        $message = $gate['invoice_number'] !== null
            ? "Login berhasil, tetapi akses operasional dikunci karena tagihan #{$gate['invoice_number']} belum dilunasi. Silakan selesaikan pembayaran untuk membuka kembali aplikasi."
            : 'Login berhasil, tetapi akses operasional dikunci karena langganan tenant sedang ditangguhkan. Silakan selesaikan pembayaran tagihan.';

        $target = $gate['invoice_id'] !== null
            ? route('billing.invoices.show', ['invoice' => $gate['invoice_id'], 'locked' => 1])
            : route('billing.invoices.index', ['locked' => 1]);

        return redirect()->to($target)->with('warning', $message);
    }

    private function isTenantScopedUser(User $user): bool
    {
        return $user->is_superadmin !== true
            && ! $user->isRegencyUser()
            && ! $user->isProvinceUser();
    }

    private function tenantLoginDomain(User $user): ?string
    {
        $tenant = $this->tenantForUser($user);
        if ($tenant === null) {
            return null;
        }

        $metadata = is_array($tenant->metadata) ? $tenant->metadata : [];
        $domains = $metadata['domains'] ?? ($metadata['domain'] ?? []);
        $domains = is_array($domains) ? $domains : [$domains];

        foreach ($domains as $domain) {
            if (! is_string($domain)) {
                continue;
            }

            $clean = strtolower(trim($domain));
            $clean = preg_replace('#^https?://#', '', $clean);
            $clean = trim((string) explode('/', $clean)[0]);

            if ($clean !== '') {
                return $clean;
            }
        }

        return null;
    }

    private function tenantForUser(User $user): ?Tenant
    {
        if ($user->tenant_id !== null) {
            return Tenant::query()->find($user->tenant_id);
        }

        return $user->memberships()
            ->with('tenant')
            ->where('status', 'active')
            ->first()?->tenant;
    }
}
