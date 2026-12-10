<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

abstract class TestCase extends BaseTestCase
{
    protected function useInMemorySsoStore(): void
    {
        config()->set('cache.stores.sso', ['driver' => 'array', 'serialize' => false]);

        Cache::purge('sso');
        Cache::store('sso')->flush();
    }

    protected function tearDown(): void
    {
        try {
            DB::connection('platform')->disconnect();
            DB::connection('tenant')->disconnect();
        } catch (\Throwable) {
        }

        parent::tearDown();
    }
}
