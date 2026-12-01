<?php

namespace GP247\Core\AdminShell\Http\Livewire;

use GP247\Core\AdminShell\Infrastructure\AdminAlert;
use GP247\Core\AdminShell\Infrastructure\GP247AdminComponent;
use GP247\Core\Support\Cache\CacheActionRegistry;
use GP247\Core\Support\Health\CacheStoreCheck;
use GP247\Core\Support\Health\HealthText;
use Illuminate\Contracts\View\View;

/**
 * "Performance & cache" screen (route admin_cache_config.index): whether the cache store works,
 * buttons to clear / rebuild caches without a command line, when to move to Redis, and the
 * lookup-list cache settings (CacheConfigForm, embedded). Gated by `admin_config` like the
 * settings it replaced.
 *
 * @aidlc-unit admin-shell
 * @aidlc-story US-AUI-performance-cache-screen, US-AUI-cache-config-hardening
 * @aidlc-adr admin-shell_performance-cache-screen
 */
class PerformanceCacheScreen extends GP247AdminComponent
{
    protected ?string $permission = 'admin_config';

    /**
     * Run one registered cache button.
     *
     * WHY a key, not a class: the request only names an entry of the registry, so a crafted
     * request cannot make the screen instantiate an arbitrary class.
     *
     * @param string $key Registry key of the button.
     * @return void
     * @throws \GP247\Core\AdminShell\Domain\AuthorizationException When the admin may not change settings.
     *
     * @aidlc-unit admin-shell
     * @aidlc-story US-AUI-performance-cache-screen
     */
    public function runAction(string $key): void
    {
        $this->authorizeAction('update');
        if (!CacheActionRegistry::has($key)) {
            $this->notify('error', gp247_language_render('admin.cache.action_failed'));

            return;
        }

        try {
            CacheActionRegistry::run($key);
        } catch (\Throwable $e) {
            // The message may hold paths or SQL: logged for the developer, not shown on screen.
            gp247_report('Cache action "' . $key . '" failed: ' . $e->getMessage());
            $this->notify('error', gp247_language_render('admin.cache.action_failed'));

            return;
        }

        $this->notify('success', gp247_language_render('admin.cache.action_done'));
    }

    /**
     * What the status block shows.
     *
     * @return array{driver: string, alert: ?AdminAlert, config_cached: bool, routes_cached: bool}
     */
    private function status(): array
    {
        $store = (string) config('cache.default');
        try {
            $alert = (new CacheStoreCheck())->evaluate();
        } catch (\Throwable $e) {
            gp247_report('Cache status check failed: ' . $e->getMessage());
            $alert = null;
        }

        return [
            'driver' => (string) config('cache.stores.' . $store . '.driver', $store),
            'alert' => $alert,
            'config_cached' => is_file(app()->getCachedConfigPath()),
            'routes_cached' => is_file(app()->getCachedRoutesPath()),
        ];
    }

    /**
     * Language key of the one-line effect of the lookup-list cache on the current driver.
     *
     * @param string $driver
     * @return string
     */
    private function lookupEffectKey(string $driver): string
    {
        return match ($driver) {
            'redis', 'memcached', 'dynamodb', 'apc', 'octane' => 'admin.cache.lookup_effect_memory',
            'array', 'null' => 'admin.cache.lookup_effect_none',
            default => 'admin.cache.lookup_effect_database',
        };
    }

    /**
     * @return View
     */
    public function render(): View
    {
        $status = $this->status();

        return view('gp247-admin::livewire.performance-cache', [
            'status' => $status,
            'actions' => CacheActionRegistry::all(),
            'lookupEffect' => gp247_language_render($this->lookupEffectKey($status['driver'])),
            'docUrl' => HealthText::doc('cache-system', 'system'),
        ])->layout('gp247-admin::layouts.admin', [
            'title' => gp247_language_render('admin.cache.title'),
        ]);
    }
}
