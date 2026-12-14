<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Domain\Access\Services\PermissionChecker;
use App\Models\Platform\Tenant;
use App\Models\Platform\TenantMembership;
use App\Models\User;
use App\Tenancy\Services\ShardConnectionManager;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantResolver;
use DomainException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class HoldingSsoController
{
    private const ROLE_MAP = [
        'tenant_owner' => 'admin',
        'tenant_staff' => 'admin',
    ];

    public function __invoke(
        Request $request,
        TenantResolver $resolver,
        TenantContext $context,
        ShardConnectionManager $connections,
        PermissionChecker $permissions,
    ): RedirectResponse {
        try {
            $token = $request->query('token');
            if (! is_string($token) || $token === '') {
                return $this->redirectFailed($request);
            }

            $payload = Cache::store('sso')->pull('sso:'.hash('sha256', $token));
            if (! is_array($payload) || ! $this->isValidPayload($payload) || ! $this->hasValidSignature($payload)) {
                return $this->redirectFailed($request);
            }

            $role = self::ROLE_MAP[$payload['role']] ?? null;
            if ($role === null) {
                return $this->redirectFailed($request, 'Peran SSO tidak dapat digunakan di aplikasi ini.');
            }

            try {
                $tenant = $this->resolveTenant($resolver, $payload['sub_tenant_code']);
            } catch (Throwable) {
                return $this->redirectFailed($request, 'Tenant tujuan tidak ditemukan atau tidak tersedia.');
            }

            $placement = $tenant->placement;
            $shard = $placement?->shard;
            if ($placement === null || $shard === null) {
                throw new RuntimeException('Tenant placement is incomplete.');
            }

            $connections->connect($shard);
            $context->initialize($tenant, $placement, $shard);

            $user = DB::connection('platform')->transaction(function () use ($payload, $tenant, $permissions, $role): User {
                $user = $this->findUserForSso($payload);
                if ($user !== null && (
                    ($user->tenant_id !== null && (int) $user->tenant_id !== (int) $tenant->row_id)
                    || $user->memberships()->where('tenant_id', '!=', $tenant->row_id)->exists()
                )) {
                    throw new DomainException('Akun ini sudah terdaftar pada tenant lain. Hubungi administrator.');
                }

                $values = [
                    'name' => $payload['name'],
                    'tenant_id' => $tenant->row_id,
                    'status' => 'active',
                    'last_login_at' => now(),
                ];

                $identityPublicId = $this->identityPublicId($payload);
                if ($identityPublicId !== null) {
                    $values['identity_public_id'] = $identityPublicId;
                }

                if ($user === null) {
                    $publicId = (string) Str::ulid();
                    $user = User::query()->create([
                        ...$values,
                        'public_id' => $publicId,
                        'email' => $payload['email'],
                        'username' => 'holding_'.Str::lower(Str::random(16)),
                        'phone' => 'pending-wa-'.substr(md5($publicId), 0, 8),
                        'password' => Str::random(64),
                    ]);
                } else {
                    $user->forceFill($values)->save();
                }

                TenantMembership::query()->updateOrCreate(
                    ['user_id' => $user->row_id, 'tenant_id' => $tenant->row_id],
                    ['status' => 'active', 'joined_at' => now()],
                );

                $permissions->assignRole($user, $role);

                return $user;
            });

            $guard = Auth::guard('web');
            if ($guard->check()) {
                $guard->logout();
            }
            $guard->login($user);
            $request->session()->regenerate();

            $passwordHash = $user->getAuthPassword();
            if (method_exists($guard, 'hashPasswordForCookie')) {
                $passwordHash = $guard->hashPasswordForCookie($passwordHash);
            }
            $request->session()->put('password_hash_web', $passwordHash);
            $request->session()->forget('url.intended');

            return redirect()->route('dashboard');
        } catch (DomainException $exception) {
            return $this->redirectFailed($request, $exception->getMessage());
        } catch (Throwable $exception) {
            report($exception);

            return $this->redirectFailed($request);
        } finally {
            $context->clear();
        }
    }

    private function findUserForSso(array $payload): ?User
    {
        $identityPublicId = $this->identityPublicId($payload);
        if ($identityPublicId !== null) {
            $user = User::query()->where('identity_public_id', $identityPublicId)->lockForUpdate()->first();
            if ($user !== null) {
                return $user;
            }
        }

        $user = User::query()->where('email', $payload['email'])->lockForUpdate()->first();
        if ($user !== null) {
            return $user;
        }

        $username = $this->optionalString($payload, 'username')
            ?? $this->optionalString($payload, 'legacy_username');
        if ($username !== null) {
            $user = User::query()->where('username', $username)->lockForUpdate()->first();
            if ($user !== null) {
                return $user;
            }
        }

        $legacyUserId = $this->optionalIdentifier($payload, 'legacy_user_id');
        if ($legacyUserId !== null) {
            return User::query()->where('phone', 'sidbm-legacy-'.$legacyUserId)->lockForUpdate()->first();
        }

        return null;
    }

    private function identityPublicId(array $payload): ?string
    {
        $value = $payload['user']['public_id'] ?? $payload['public_id'] ?? null;
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    private function optionalString(array $payload, string $key): ?string
    {
        $value = $payload[$key] ?? null;
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    private function optionalIdentifier(array $payload, string $key): ?string
    {
        $value = $payload[$key] ?? null;
        if (is_int($value) && $value > 0) {
            return (string) $value;
        }
        if (is_string($value)) {
            $value = trim($value);

            return $value === '' ? null : $value;
        }

        return null;
    }

    private function isValidPayload(array $payload): bool
    {
        foreach (['tenant_application_id', 'user_id', 'email', 'name', 'role', 'tenant_name', 'sub_tenant_code', 'exp'] as $key) {
            if (! array_key_exists($key, $payload)) {
                return false;
            }
        }

        return is_numeric($payload['tenant_application_id']) && (int) $payload['tenant_application_id'] > 0
            && is_numeric($payload['user_id']) && (int) $payload['user_id'] > 0
            && is_string($payload['email']) && filter_var($payload['email'], FILTER_VALIDATE_EMAIL) !== false
            && is_string($payload['name']) && trim($payload['name']) !== ''
            && is_string($payload['role']) && $payload['role'] !== ''
            && ($payload['tenant_name'] === null || is_string($payload['tenant_name']))
            && ($payload['sub_tenant_code'] === null || is_string($payload['sub_tenant_code']))
            && is_numeric($payload['exp']) && (int) $payload['exp'] > now()->timestamp
            && $this->hasValidOptionalIdentityFields($payload);
    }

    private function hasValidOptionalIdentityFields(array $payload): bool
    {
        foreach (['username', 'legacy_username', 'public_id'] as $key) {
            if (array_key_exists($key, $payload) && $payload[$key] !== null) {
                if (! is_string($payload[$key]) || trim($payload[$key]) === '') {
                    return false;
                }
            }
        }

        if (array_key_exists('legacy_user_id', $payload) && $payload['legacy_user_id'] !== null) {
            $legacyUserId = $payload['legacy_user_id'];
            if (! (is_int($legacyUserId) && $legacyUserId > 0)
                && ! (is_string($legacyUserId) && trim($legacyUserId) !== '')) {
                return false;
            }
        }

        return true;
    }

    private function hasValidSignature(array $payload): bool
    {
        $secret = (string) config('services.holding_sso.secret', '');
        $signature = $payload['signature'] ?? null;

        if ($secret === '') {
            return $signature === null;
        }
        if (! is_string($signature)) {
            return false;
        }

        unset($payload['signature']);

        return hash_equals(hash_hmac('sha256', json_encode($payload, JSON_THROW_ON_ERROR), $secret), $signature);
    }

    private function resolveTenant(TenantResolver $resolver, ?string $subTenantCode): Tenant
    {
        $code = trim($subTenantCode ?? '');
        if ($code === '') {
            return $resolver->resolveByCode((string) config('tenancy.local_tenant', 'local'));
        }

        try {
            return $resolver->resolveByCode($code);
        } catch (ModelNotFoundException $exception) {
            $suffix = '-siupk';
            if (! str_ends_with($code, $suffix) || strlen($code) <= strlen($suffix)) {
                throw $exception;
            }

            return $resolver->resolveByCode(substr($code, 0, -strlen($suffix)));
        }
    }

    private function redirectFailed(Request $request, string $message = 'Sesi masuk cepat tidak valid atau sudah kedaluwarsa.'): RedirectResponse
    {
        Auth::guard('web')->logout();
        $request->session()->forget('password_hash_web');

        return redirect()->route('login')->with('error', $message);
    }
}
