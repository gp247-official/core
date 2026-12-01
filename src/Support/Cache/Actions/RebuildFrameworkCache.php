<?php

namespace GP247\Core\Support\Cache\Actions;

use GP247\Core\Support\Cache\CacheAction;
use GP247\Core\Support\Cache\FrameworkCacheRebuilder;

/**
 * Same as `php artisan gp247:cache-rebuild`, for sites without a command line: the route and
 * config caches are rebuilt only when the site already uses them, compiled views are always
 * cleared. It never turns on a cache the site does not use.
 *
 * The rebuild runs right after the page has answered (FrameworkCacheRebuilder explains why); a
 * failure is written to the site error log and the status block shows the result on the next
 * load.
 *
 * @aidlc-unit admin-shell
 * @aidlc-story US-AUI-performance-cache-screen
 * @aidlc-adr admin-shell_performance-cache-screen, system-cli_cache-rebuild-scope
 */
class RebuildFrameworkCache implements CacheAction
{
    /**
     * @return void
     */
    public function run(): void
    {
        FrameworkCacheRebuilder::rebuildAfterResponse();
    }
}
