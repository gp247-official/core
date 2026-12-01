<?php

namespace GP247\Core\Support\Cache\Actions;

use GP247\Core\Support\Cache\CacheAction;

/**
 * Clears the data GP247 caches (lookup lists of categories, pages, countries) by group — never a
 * global flush, which would also drop locks, sign-in limits and confirmation codes.
 *
 * @aidlc-unit admin-shell
 * @aidlc-story US-AUI-performance-cache-screen
 * @aidlc-adr admin-shell_performance-cache-screen
 */
class ClearGp247Data implements CacheAction
{
    /**
     * @return void
     * @throws \RuntimeException When the cache store refused the change.
     */
    public function run(): void
    {
        $result = gp247_cache_clear('cache_all');
        if (!empty($result['error'])) {
            throw new \RuntimeException((string) ($result['msg'] ?? 'Cache clear failed'));
        }
    }
}
