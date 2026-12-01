<?php

namespace GP247\Core\Support\Cache;

use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;

use function Illuminate\Support\defer;

/**
 * Rebuilds the framework caches after an extension change, for `gp247:cache-rebuild` and the
 * "Rebuild" button: the route and config caches only when the site already uses them (never
 * turning a cache on), compiled views always.
 *
 * WHY after the response in a web request: `config:cache` boots a second application inside the
 * process to read fresh config. It leaves that application as the global container and facade
 * root and resets framework state the running request still needs (a Livewire answer was lost).
 * A web request therefore clears views now and rebuilds route / config caches right after the
 * page has answered; the command line rebuilds at once. Either way the process ends on its own
 * application.
 *
 * @aidlc-unit system-cli
 * @aidlc-story US-CLI-003, US-AUI-performance-cache-screen
 * @aidlc-adr system-cli_cache-rebuild-scope
 */
final class FrameworkCacheRebuilder
{
    /** Longest time (seconds) one rebuild may hold the lock. */
    private const LOCK_SECONDS = 300;

    /** Longest time (seconds) to wait for a rebuild already running. */
    private const LOCK_WAIT_SECONDS = 30;

    /**
     * Rebuild now on the command line, after the response in a web request.
     *
     * @return void
     * @throws \Throwable On the command line, what rebuildNow() throws.
     */
    public static function rebuild(): void
    {
        if (self::servesRequests()) {
            // view:clear only deletes files; it is safe in the middle of the request.
            Artisan::call('view:clear');
            self::rebuildAfterResponse();

            return;
        }
        self::rebuildNow();
    }

    /**
     * Schedule rebuildNow() for right after the response; a failure is reported, not thrown.
     *
     * @return void
     */
    public static function rebuildAfterResponse(): void
    {
        // WHY always(): Laravel skips deferred callbacks when the response is an error (status
        // 400+); the extension change itself is already done, so its caches must still follow.
        defer(function () {
            try {
                self::rebuildNow();
            } catch (\Throwable $e) {
                gp247_report('Cache rebuild failed: ' . $e->getMessage());
            }
        }, 'gp247-cache-rebuild')->always();
    }

    /**
     * Rebuild now.
     *
     * @return void
     * @throws \RuntimeException When another rebuild held the lock for too long, or a cache the site uses was not built again.
     * @throws \Throwable What the framework commands throw.
     */
    public static function rebuildNow(): void
    {
        $lock = self::acquireLock();
        $app = Container::getInstance();
        try {
            // WHY these accessors: they carry the framework format version and honour the
            // APP_ROUTES_CACHE / APP_CONFIG_CACHE overrides (ADR system-cli_cache-rebuild-scope).
            $configPath = $app->getCachedConfigPath();
            $routesPath = $app->getCachedRoutesPath();
            $configCached = is_file($configPath);
            $routesCached = is_file($routesPath);
            if ($routesCached) {
                Artisan::call('route:clear');
                Artisan::call('route:cache');
            }
            if ($configCached) {
                Artisan::call('config:clear');
                Artisan::call('config:cache');
            }
            // WHY always: view:clear only deletes files that recompile on demand, so it never turns
            // a cache on; Blade's mtime check misses a newly published view whose file time is not
            // newer than the compiled one (tarball checkout, clock skew), so it must be explicit.
            Artisan::call('view:clear');
        } finally {
            self::restoreApplication($app);
            try {
                $lock?->release();
            } catch (\Throwable $e) {
                gp247_report('Cache rebuild lock release failed: ' . $e->getMessage());
            }
        }

        if (($configCached && !is_file($configPath)) || ($routesCached && !is_file($routesPath))) {
            throw new \RuntimeException('The config or route cache was cleared but could not be built again.');
        }
    }

    /**
     * Whether this process answers web requests (rebuild after the response), not a command.
     *
     * WHY octane: Octane workers run under the CLI SAPI but serve requests.
     *
     * @return bool
     */
    private static function servesRequests(): bool
    {
        return !app()->runningInConsole() || app()->bound('octane');
    }

    /**
     * Put the process back on its own application after config:cache booted a second one: the
     * container and facade root, and the static resolvers the second app's providers replaced.
     *
     * @param \Illuminate\Container\Container $app
     * @return void
     */
    private static function restoreApplication($app): void
    {
        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        if ($app->bound('db')) {
            Model::setConnectionResolver($app['db']);
        }
        if ($app->bound('events')) {
            Model::setEventDispatcher($app['events']);
        }
    }

    /**
     * Take the lock that stops two rebuilds writing the cache files at once, waiting for a rebuild
     * already running (it may have read the config before this caller's change).
     *
     * @return \Illuminate\Contracts\Cache\Lock|null Null when the store has no locks or the lock store failed.
     * @throws \RuntimeException When another rebuild held the lock longer than the wait.
     */
    private static function acquireLock()
    {
        try {
            $store = Cache::getStore();
            if (!$store instanceof LockProvider) {
                return null;
            }
            $lock = $store->lock('gp247:cache-rebuild', self::LOCK_SECONDS);
            $lock->block(self::LOCK_WAIT_SECONDS);

            return $lock;
        } catch (LockTimeoutException $e) {
            throw new \RuntimeException('Another cache rebuild is still running.');
        } catch (\Throwable $e) {
            // WHY go on without the lock: the default store is the database; a lock-table error
            // must not skip the rebuild (and the view clear) altogether.
            gp247_report('Cache rebuild lock unavailable: ' . $e->getMessage());

            return null;
        }
    }
}
