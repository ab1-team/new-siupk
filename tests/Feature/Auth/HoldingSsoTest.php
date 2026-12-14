<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\Platform\DatabaseShard;
use App\Models\Platform\Tenant;
use App\Models\Platform\TenantPlacement;
use App\Models\User;
use App\Tenancy\Services\TenantRegistrySynchronizer;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class HoldingSsoTest extends TestCase
{
    private string $tenantDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.holding_sso.secret' => 'holding-sso-secret',
            'app.url' => 'https://next.siupk.com',
        ]);

        $this->useInMemorySsoStore();

        $database = tempnam(sys_get_temp_dir(), 'siupk-holding-sso-');
        if ($database === false) {
            self::fail('Unable to create a temporary tenant database.');
        }
        $this->tenantDatabase = $database;

        config([
            'database.connections.tenant.driver' => 'sqlite',
            'database.connections.tenant.database' => $this->tenantDatabase,
        ]);

        DB::purge('platform');
        DB::purge('tenant');

        $this->assertSame(0, Artisan::call('migrate', [
            '--database' => 'platform',
            '--path' => base_path('database/migrations/platform'),
            '--realpath' => true,
        ]));

        $this->assertSame(0, Artisan::call('migrate', [
            '--database' => 'tenant',
            '--path' => base_path('database/migrations/shard'),
            '--realpath' => true,
        ]));
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        foreach ([$this->tenantDatabase, $this->tenantDatabase.'-wal', $this->tenantDatabase.'-shm'] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function test_payload_without_signature_redirects_to_login_with_an_error(): void
    {
        $token = $this->storeToken($this->payload());

        $this->get('/auth/holding?token='.$token)
            ->assertStatus(302)
            ->assertRedirect(route('login'))
            ->assertSessionHas('error');

        $this->assertGuest('web');
    }

    public function test_token_missing_from_cache_redirects_to_login_with_an_error(): void
    {
        $this->get('/auth/holding?token=unknown-token')
            ->assertStatus(302)
            ->assertRedirect(route('login'))
            ->assertSessionHas('error');

        $this->assertGuest('web');
    }

    public function test_email_only_payload_creates_a_user_when_no_match_exists(): void
    {
        $this->createTenant();
        $usersBefore = User::query()->count();

        $response = $this->get('/auth/holding?token='.$this->storeToken($this->signedPayload()));

        $response->assertStatus(302)->assertRedirect(route('dashboard'));
        $response->assertSessionHas('password_hash_web');
        $this->assertSame($usersBefore + 1, User::query()->count());

        $created = User::query()->where('email', 'holding-sso@example.test')->firstOrFail();
        $this->assertStringStartsWith('holding_', $created->username);
        $this->assertAuthenticatedAs($created);
    }

    public function test_payload_with_existing_username_uses_legacy_user_without_creating_duplicate(): void
    {
        $this->createTenant();
        $legacyUser = $this->createLegacyUser('Direktur476', 'sidbm-legacy-476');
        $usersBefore = User::query()->count();

        $response = $this->get('/auth/holding?token='.$this->storeToken(
            $this->signedPayload(['username' => 'Direktur476'])
        ));

        $response->assertStatus(302)->assertRedirect(route('dashboard'));
        $this->assertSame($usersBefore, User::query()->count());
        $this->assertAuthenticatedAs($legacyUser);
        $this->assertNotNull($legacyUser->fresh()->last_login_at);
    }

    public function test_payload_with_legacy_username_alias_uses_existing_user_without_creating_duplicate(): void
    {
        $this->createTenant();
        $legacyUser = $this->createLegacyUser('Bendahara476', 'sidbm-legacy-477');
        $usersBefore = User::query()->count();

        $response = $this->get('/auth/holding?token='.$this->storeToken(
            $this->signedPayload(['legacy_username' => 'Bendahara476'])
        ));

        $response->assertStatus(302)->assertRedirect(route('dashboard'));
        $this->assertSame($usersBefore, User::query()->count());
        $this->assertAuthenticatedAs($legacyUser);
    }

    public function test_payload_with_legacy_user_id_matches_legacy_phone_without_creating_duplicate(): void
    {
        $this->createTenant();
        $legacyUser = $this->createLegacyUser('Kasir476', 'sidbm-legacy-476');
        $usersBefore = User::query()->count();

        $response = $this->get('/auth/holding?token='.$this->storeToken(
            $this->signedPayload(['legacy_user_id' => 476])
        ));

        $response->assertStatus(302)->assertRedirect(route('dashboard'));
        $this->assertSame($usersBefore, User::query()->count());
        $this->assertAuthenticatedAs($legacyUser);
    }

    public function test_payload_without_identity_match_creates_a_new_user(): void
    {
        $this->createTenant();
        $usersBefore = User::query()->count();

        $response = $this->get('/auth/holding?token='.$this->storeToken($this->signedPayload([
            'email' => 'unmatched-holding-user@example.test',
        ])));

        $response->assertStatus(302)->assertRedirect(route('dashboard'));
        $this->assertSame($usersBefore + 1, User::query()->count());

        $created = User::query()->where('email', 'unmatched-holding-user@example.test')->firstOrFail();
        $this->assertAuthenticatedAs($created);
    }

    /**
     * @return array<string, int|string>
     */
    private function payload(): array
    {
        return [
            'tenant_application_id' => 17,
            'user_id' => 41,
            'email' => 'holding-sso@example.test',
            'name' => 'Holding User',
            'role' => 'tenant_owner',
            'tenant_name' => 'Holding Tenant',
            'sub_tenant_code' => 'negara',
            'exp' => now()->addSeconds(60)->timestamp,
        ];
    }

    /**
     * @param  array<string, int|string>  $overrides
     * @return array<string, int|string>
     */
    private function signedPayload(array $overrides = []): array
    {
        $payload = [...$this->payload(), ...$overrides];
        $payload['signature'] = hash_hmac(
            'sha256',
            json_encode($payload, JSON_THROW_ON_ERROR),
            (string) config('services.holding_sso.secret'),
        );

        return $payload;
    }

    private function createTenant(): Tenant
    {
        $shard = DatabaseShard::query()->create([
            'public_id' => (string) Str::ulid(),
            'code' => 'primary',
            'name' => 'Primary Shard',
            'driver' => 'sqlite',
            'host' => '127.0.0.1',
            'port' => 3306,
            'database_name' => $this->tenantDatabase,
            'credential_reference' => 'sqlite',
            'placement_type' => 'shared',
            'status' => 'active',
        ]);

        $tenant = Tenant::query()->create([
            'public_id' => (string) Str::ulid(),
            'code' => 'negara',
            'name' => 'Holding Tenant',
            'status' => 'active',
            'timezone' => 'Asia/Jakarta',
            'metadata' => ['domains' => ['next.siupk.com']],
            'provisioned_at' => now(),
        ]);

        TenantPlacement::query()->create([
            'tenant_id' => $tenant->row_id,
            'shard_id' => $shard->row_id,
            'status' => 'active',
            'placed_at' => now(),
        ]);

        app(TenantRegistrySynchronizer::class)->sync($tenant);

        return $tenant;
    }

    private function createLegacyUser(string $username, string $phone): User
    {
        return User::query()->create([
            'public_id' => (string) Str::ulid(),
            'name' => $username,
            'email' => null,
            'phone' => $phone,
            'username' => $username,
            'password' => 'legacy-password',
            'status' => 'active',
        ]);
    }

    /**
     * @param  array<string, int|string>  $payload
     */
    private function storeToken(array $payload): string
    {
        $token = bin2hex(random_bytes(32));
        Cache::store('sso')->put('sso:'.hash('sha256', $token), $payload, now()->addSeconds(60));

        return $token;
    }
}
