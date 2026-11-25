<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Tenancy\Services\PublicSiteResolver;
use Tests\Concerns\BuildsTenantTestDatabase;
use Tests\TestCase;

/**
 * Domain tenant yang sudah dihapus tidak boleh lagi menampilkan form login (HTTP 200).
 */
final class UnknownTenantLoginTest extends TestCase
{
    use BuildsTenantTestDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rebuildTenantTestDatabases();
        $this->clearTenantTestContext();
    }

    protected function tearDown(): void
    {
        $this->clearTenantTestContext();
        parent::tearDown();
    }

    public function test_unknown_tenant_domain_login_returns_404(): void
    {
        $this->get('http://domain-tidak-terdaftar.test/login')->assertNotFound();
    }

    public function test_platform_host_login_still_works(): void
    {
        $this->get('http://localhost/login')->assertOk();
    }

    public function test_registered_tenant_domain_renders_login(): void
    {
        $this->testTenant->forceFill([
            'metadata' => ['domains' => ['bumdes-sukamaju.test']],
        ])->save();
        app(PublicSiteResolver::class)->flush();

        $this->get('http://bumdes-sukamaju.test/login')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Auth/Login')
                ->where('centralLogin', false));
    }
}
