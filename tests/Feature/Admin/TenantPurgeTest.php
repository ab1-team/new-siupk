<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\Platform\Tenant;
use App\Models\User;
use App\Services\TenantRegistrationService;
use App\Tenancy\Services\PublicSiteResolver;
use App\Tenancy\Services\TenantPurgeService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Concerns\BuildsTenantTestDatabase;
use Tests\TestCase;

/**
 * Regresi untuk siklus hidup tenant: hapus -> buat ulang dengan kode yang sama.
 *
 * Kasus nyata yang pernah gagal: `tenant_registry` tidak punya kolom
 * `tenant_id`, sehingga pembersihan manual meninggalkan baris registry dan
 * provisioning ulang gagal dengan "Duplicate entry ... tenant_registry_code_unique".
 */
final class TenantPurgeTest extends TestCase
{
    use BuildsTenantTestDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(PreventRequestForgery::class);
        $this->rebuildTenantTestDatabases();
        $this->clearTenantTestContext();
    }

    protected function tearDown(): void
    {
        $this->clearTenantTestContext();
        parent::tearDown();
    }

    public function test_purge_removes_platform_shard_and_registry_rows(): void
    {
        $tenant = $this->testTenant;
        $id = (int) $tenant->row_id;

        $user = User::query()->create([
            'public_id' => (string) Str::ulid(),
            'name' => 'Tenant Admin',
            'email' => 'purge-admin@example.test',
            'username' => 'tenant-a.admin',
            'password' => 'secret-password',
            'status' => 'active',
            'tenant_id' => $id,
        ]);

        Schema::connection('tenant')->create('simp_products_t'.$id, function (Blueprint $table): void {
            $table->id();
            $table->string('name')->nullable();
        });
        DB::connection('tenant')->table('simp_products_t'.$id)->insert(['name' => 'Simpanan Pokok']);

        $summary = app(TenantPurgeService::class)->purge($tenant);

        $this->assertSame($id, $summary['tenant_id']);
        $this->assertTrue($summary['tenant_deleted']);
        $this->assertDatabaseMissing('tenants', ['row_id' => $id], 'platform');
        $this->assertDatabaseMissing('users', ['row_id' => $user->row_id], 'platform');
        $this->assertDatabaseMissing('tenant_placements', ['tenant_id' => $id], 'platform');

        $this->assertSame(0, DB::connection('tenant')->table('tenant_registry')->where('id', $id)->count());
        $this->assertSame(0, DB::connection('tenant')->table('tenant_registry')->where('code', $tenant->code)->count());
        $this->assertFalse(Schema::connection('tenant')->hasTable('simp_products_t'.$id));
        $this->assertContains('simp_products_t'.$id, $summary['dropped_tables']);
    }

    public function test_tenant_code_can_be_reused_after_purge(): void
    {
        $code = (string) $this->testTenant->code;

        app(TenantPurgeService::class)->purge($this->testTenant);

        $result = app(TenantRegistrationService::class)->register([
            'name' => 'Tenant A',
            'code' => $code,
            'district_code' => '320101',
            'with_simpanan' => false,
        ]);

        $tenant = $result['tenant'];

        $this->assertSame($code, $tenant->code);
        $this->assertSame('active', $tenant->status);
        $this->assertNotNull($tenant->provisioned_at);

        $this->assertSame(1, DB::connection('tenant')->table('tenant_registry')->where('code', $code)->count());
        $this->assertSame(
            (int) $tenant->row_id,
            (int) DB::connection('tenant')->table('tenant_registry')->where('code', $code)->value('id'),
        );
        $this->assertDatabaseHas('tenants', ['code' => $code, 'status' => 'active'], 'platform');
    }

    public function test_failed_provisioning_rolls_back_without_orphan_tenant(): void
    {
        // Baris registry "basi" dengan kode yang akan dipakai: memicu unique
        // constraint saat provisioning, sehingga jalur rollback dieksekusi.
        DB::connection('tenant')->table('tenant_registry')->insert([
            'id' => 9999,
            'public_id' => (string) Str::ulid(),
            'code' => 'rollback-demo',
            'name' => 'Stale Registry Row',
            'status' => 'active',
            'synced_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $failed = false;

        try {
            app(TenantRegistrationService::class)->register([
                'name' => 'Rollback Demo',
                'code' => 'rollback-demo',
                'district_code' => '320101',
                'with_simpanan' => false,
            ]);
        } catch (RuntimeException) {
            $failed = true;
        }

        $this->assertTrue($failed, 'Provisioning seharusnya gagal karena konflik registry.');
        $this->assertDatabaseMissing('tenants', ['code' => 'rollback-demo'], 'platform');
        $this->assertSame(0, DB::connection('tenant')->table('tenant_registry')->where('code', 'rollback-demo')->count());
        $this->assertSame(0, DB::connection('tenant')->table('tenant_registry')->where('id', 9999)->count());
    }

    public function test_purge_command_rejects_codes_outside_allowlist(): void
    {
        config(['tenancy.purge_allowlist' => ['demo']]);

        $this->artisan('tenancy:purge', ['code' => (string) $this->testTenant->code])->assertFailed();

        $this->assertDatabaseHas('tenants', ['row_id' => (int) $this->testTenant->row_id], 'platform');
    }

    public function test_purge_command_dry_run_does_not_delete(): void
    {
        $this->artisan('tenancy:purge', [
            'code' => (string) $this->testTenant->code,
            '--force' => true,
            '--dry-run' => true,
        ])->assertSuccessful();

        $this->assertDatabaseHas('tenants', ['row_id' => (int) $this->testTenant->row_id], 'platform');
        $this->assertSame(1, DB::connection('tenant')->table('tenant_registry')->where('id', (int) $this->testTenant->row_id)->count());
    }

    public function test_purge_endpoint_rejects_wrong_confirm_code(): void
    {
        $tenant = $this->testTenant;

        $response = $this->actingAs($this->superadmin())
            ->post(route('admin.tenants.purge', $tenant), [
                'confirm_code' => 'kode-salah',
            ]);

        $response->assertSessionHasErrors('confirm_code');

        $this->assertDatabaseHas('tenants', ['row_id' => (int) $tenant->row_id], 'platform');
        $this->assertSame(1, DB::connection('tenant')->table('tenant_registry')->where('id', (int) $tenant->row_id)->count());
    }

    public function test_purge_endpoint_deletes_with_exact_confirm_code(): void
    {
        $tenant = $this->testTenant;
        $id = (int) $tenant->row_id;

        $response = $this->actingAs($this->superadmin())
            ->post(route('admin.tenants.purge', $tenant), [
                'confirm_code' => (string) $tenant->code,
            ]);

        $response->assertRedirect(route('admin.tenants.index'));

        $this->assertDatabaseMissing('tenants', ['row_id' => $id], 'platform');
        $this->assertSame(0, DB::connection('tenant')->table('tenant_registry')->where('id', $id)->count());
    }

    public function test_demo_tenant_can_be_recreated_repeatedly(): void
    {
        $this->testTenant->forceFill([
            'metadata' => ['domains' => ['demo.siupknext.test']],
        ])->save();

        config([
            'tenancy.demo_tenant_code' => (string) $this->testTenant->code,
            'tenancy.demo_reset.name' => 'Tenant A',
            'tenancy.demo_reset.domain' => 'demo.siupknext.test',
            'tenancy.demo_reset.district_code' => '320101',
        ]);

        $this->artisan('tenancy:recreate-demo', ['--password' => 'Demo#2026!'])->assertSuccessful();
        $this->artisan('tenancy:recreate-demo', ['--password' => 'Demo#2026!'])->assertSuccessful();

        $tenant = Tenant::query()->where('code', (string) $this->testTenant->code)->first();

        $this->assertNotNull($tenant);
        $this->assertSame('active', $tenant->status);
        $this->assertContains('demo.siupknext.test', (array) ($tenant->metadata['domains'] ?? []));
        $this->assertSame(1, DB::connection('tenant')->table('tenant_registry')->where('code', $tenant->code)->count());
        $this->assertSame(1, DB::connection('tenant')->table('tenant_registry')->where('id', (int) $tenant->row_id)->count());

        // Cache resolver harus di-flush agar host demo langsung menunjuk tenant baru.
        app(PublicSiteResolver::class)->flush();
    }

    private function superadmin(): User
    {
        return User::query()->create([
            'public_id' => (string) Str::ulid(),
            'tenant_id' => null,
            'name' => 'Super Admin',
            'username' => 'superadmin_'.Str::lower(Str::random(5)),
            'email' => 'superadmin_'.Str::lower(Str::random(5)).'@example.test',
            'password' => 'password',
            'status' => 'active',
            'is_superadmin' => true,
        ]);
    }
}
