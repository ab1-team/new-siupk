<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Identity;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class IdentitySyncController extends Controller
{
    private const EVENTS = ['identity.created', 'identity.updated', 'identity.password_reset'];

    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'event' => ['required', 'string', 'in:'.implode(',', self::EVENTS)],
            'user' => ['required', 'array'],
            'user.public_id' => ['required', 'string', 'max:26'],
            'user.email' => ['nullable', 'string', 'email', 'max:190'],
            'user.username' => ['nullable', 'string', 'max:100'],
            'user.name' => ['nullable', 'string', 'max:150'],
            'user.phone' => ['nullable', 'string', 'max:20'],
            'user.status' => ['nullable', 'string', 'max:30'],
            'user.password_hash' => ['nullable', 'string', 'max:255'],
        ]);

        $publicId = (string) $data['user']['public_id'];
        $values = $this->values($data['user']);

        $existing = User::query()
            ->where('identity_public_id', $publicId)
            ->first();

        if ($existing === null && array_key_exists('email', $values)) {
            $existing = User::query()
                ->whereNull('identity_public_id')
                ->where('email', $values['email'])
                ->first();
        }

        if ($existing !== null) {
            DB::connection((string) config('tenancy.platform_connection', 'platform'))
                ->table('users')
                ->where('row_id', $existing->row_id)
                ->update($values + ['identity_public_id' => $publicId, 'updated_at' => now()]);

            return response()->json(['accepted' => true, 'action' => 'updated']);
        }

        DB::connection((string) config('tenancy.platform_connection', 'platform'))->table('users')->insert([
            'public_id' => (string) Str::ulid(),
            'identity_public_id' => $publicId,
            'name' => (string) ($values['name'] ?? ''),
            'email' => $values['email'] ?? null,
            'phone' => $values['phone'] ?? null,
            'username' => $values['username'] ?? $publicId,
            'password' => $values['password'] ?? Str::random(64),
            'status' => $values['status'] ?? 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['accepted' => true, 'action' => 'created']);
    }

    /**
     * @param  array<string, mixed>  $user
     * @return array<string, string|null>
     */
    private function values(array $user): array
    {
        $values = [];
        foreach (['email', 'username', 'name', 'phone', 'status'] as $field) {
            if (array_key_exists($field, $user)) {
                $value = $user[$field];
                $values[$field] = is_string($value) ? trim($value) : null;
            }
        }

        if (array_key_exists('password_hash', $user) && is_string($user['password_hash'])) {
            $values['password'] = $user['password_hash'];
        }

        return $values;
    }
}
