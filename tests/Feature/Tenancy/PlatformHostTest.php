<?php

declare(strict_types=1);

namespace Tests\Feature\Tenancy;

use App\Models\Platform\DatabaseShard;
use App\Models\Platform\Tenant;
use App\Models\Platform\TenantMembership;
use App\Models\Platform\TenantPlacement;
use App\Models\User;
use App\Tenancy\Services\PlatformHostResolver;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class PlatformHostTest extends TestCase
{
    private string $tenantDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $database = tempnam(sys_get_temp_dir(), 'siupk-platform-host-');
        if ($database === false) {
            self::fail('Unable to create a temporary tenant database.');
        }
        $this->tenantDatabase = $database;

        config([
            'app.url' => 'https://next.siupk.com',
            'site.platform_hosts' => 'central.siupk.test',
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

    public function test_app_url_host_is_not_an_enforced_platform_host(): void
    {
        $resolver = app(PlatformHostResolver::class);

        $this->assertFalse($resolver->isEnforcedPlatformHost('next.siupk.com'));
        $this->assertFalse($resolver->isPlatformHost('next.siupk.com'));
        $this->assertTrue($resolver->isEnforcedPlatformHost('central.siupk.test'));
    }

    public function test_tenant_user_can_open_dashboard_on_the_app_url_host(): void
    {
        $user = $this->createTenantUser();

        $this->actingAs($user)
            ->get('https://next.siupk.com/dashboard')
            ->assertOk();
    }

    public function test_tenant_user_is_denied_on_an_explicit_platform_host(): void
    {
        $user = $this->createTenantUser();

        $this->actingAs($user)
            ->get('https://central.siupk.test/dashboard')
            ->assertForbidden();
    }

    private function createTenantUser(): User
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
            'code' => 'holding-tenant',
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

        $user = User::query()->create([
            'public_id' => (string) Str::ulid(),
            'tenant_id' => $tenant->row_id,
            'name' => 'Tenant User',
            'email' => 'tenant@example.test',
            'phone' => '6281234567890',
            'username' => 'tenant-user',
            'password' => 'secret',
            'status' => 'active',
            'is_superadmin' => false,
        ]);

        TenantMembership::query()->create([
            'tenant_id' => $tenant->row_id,
            'user_id' => $user->row_id,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        return $user;
    }
}
