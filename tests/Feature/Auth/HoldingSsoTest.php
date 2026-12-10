<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

final class HoldingSsoTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.holding_sso.secret' => 'holding-sso-secret',
        ]);

        $this->useInMemorySsoStore();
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
     * @param  array<string, int|string>  $payload
     */
    private function storeToken(array $payload): string
    {
        $token = bin2hex(random_bytes(32));
        Cache::store('sso')->put('sso:'.hash('sha256', $token), $payload, now()->addSeconds(60));

        return $token;
    }
}
