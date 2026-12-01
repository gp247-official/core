<?php

namespace GP247\Core\Commands;

use GP247\Core\Console\GP247Command;

/**
 * Rebuild GP247 route/config/view caches (wraps gp247_extension_after_update), with
 * the same shared-host soft-degrade the helper already provides.
 *
 * @aidlc-unit system-cli
 * @aidlc-story US-CLI-003
 * @aidlc-adr system-cli_output-contract
 * @aidlc-adr system-cli_cache-rebuild-scope
 */
class CacheRebuild extends GP247Command
{
    /** @var string */
    protected $signature = 'gp247:cache-rebuild';

    /** @var string */
    protected $description = 'Rebuild GP247 route/config/view caches (after enabling/updating extensions)';

    /**
     * @return int
     */
    protected function handleGp247(): int
    {
        try {
            \GP247\Core\Support\Cache\FrameworkCacheRebuilder::rebuildNow();
        } catch (\Throwable $e) {
            gp247_report($e->getMessage());

            // WHY a failure: the site was using a cache that is now gone or stale; scripts must know.
            return $this->respondFailure('cache_rebuild_failed', 'Cache rebuild failed - details are in the site error log.');
        }
        $this->info('Cache rebuilt.');
        return $this->respondSuccess(['rebuilt' => true]);
    }
}
