<?php

namespace GP247\Core\Tests\Feature\AdminShell;

use GP247\Core\Models\AdminConfig;
use GP247\Core\Models\AdminCountry;
use GP247\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;

/**
 * The lookup lists (categories, pages, countries) use the cache only when the cache driver keeps
 * data in memory; there is no setting for it any more. With the database or file driver a cached
 * read costs about as much as reading the list itself.
 *
 * @aidlc-unit admin-shell
 * @aidlc-story US-AUI-cache-config-hardening
 * @aidlc-adr admin-shell_cache-config-hardening
 */
class CacheLookupDriverTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * @param string $driver
     * @return void
     */
    private function useDriver(string $driver): void
    {
        config(['cache.default' => 'zz_lookup', 'cache.stores.zz_lookup' => ['driver' => $driver]]);
    }

    public function test_shared_in_memory_drivers_turn_the_lookup_cache_on(): void
    {
        foreach (['redis', 'memcached', 'dynamodb'] as $driver) {
            $this->useDriver($driver);
            $this->assertTrue(gp247_cache_lookup_enabled(), $driver);
        }
    }

    public function test_other_drivers_and_per_server_caches_read_the_lists_directly(): void
    {
        foreach (['database', 'file', 'array', 'null', 'failover', 'apc', 'octane', 'zz_unknown'] as $driver) {
            $this->useDriver($driver);
            $this->assertFalse(gp247_cache_lookup_enabled(), $driver);
        }
    }

    public function test_the_old_cache_settings_no_longer_decide(): void
    {
        foreach (['cache_status', 'cache_country'] as $key) {
            AdminConfig::setConfigValue('global', $key, GP247_STORE_ID_GLOBAL, '1');
        }
        AdminConfig::forgetMemo();
        $this->useDriver('database');
        Cache::shouldReceive('remember')->never();

        $this->assertIsArray(AdminCountry::getCodeAll());
    }
}
