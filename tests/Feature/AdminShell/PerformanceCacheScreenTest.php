<?php

namespace GP247\Core\Tests\Feature\AdminShell;

use GP247\Core\AdminShell\Http\Livewire\PerformanceCacheScreen;
use GP247\Core\Support\Cache\CacheAction;
use GP247\Core\Tests\Feature\AdminShell\Support\InteractsWithAdminUser;
use GP247\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Group;

/**
 * The "Performance & cache" screen: the site owner sees whether the cache store works and
 * clears / rebuilds caches without a command line. Actions come from the
 * gp247-config.admin.cache_actions registry, so other packages can add their own.
 *
 * @aidlc-unit admin-shell
 * @aidlc-story US-AUI-performance-cache-screen
 * @aidlc-adr admin-shell_performance-cache-screen
 */
#[Group('serial')]
class PerformanceCacheScreenTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithAdminUser;

    protected function setUp(): void
    {
        parent::setUp();
        ZzRecordingCacheAction::$runs = 0;
    }

    public function test_the_screen_answers_on_the_old_cache_address(): void
    {
        $route = app('router')->getRoutes()->getByName('admin_cache_config.index');

        $this->assertNotNull($route);
        $this->assertStringContainsString(PerformanceCacheScreen::class, $route->getActionName());
    }

    public function test_a_cache_store_that_keeps_nothing_between_requests_is_shown_as_critical(): void
    {
        $this->asUser(slugs: ['admin_config']);
        config(['cache.default' => 'array']);

        Livewire::test(PerformanceCacheScreen::class)
            ->assertSeeHtml('data-testid="admin-shell-cache-status"')
            ->assertSeeHtml('data-level="critical"')
            ->assertSee('CACHE_STORE');
    }

    public function test_the_database_store_shows_how_many_expired_rows_wait_to_be_cleaned(): void
    {
        $this->asUser(slugs: ['admin_config']);
        config(['cache.default' => 'database']);
        $store = config('cache.stores.database');
        DB::connection($store['connection'] ?? null)->table($store['table'] ?? 'cache')->insert([
            ['key' => 'zzscreen:1', 'value' => serialize(1), 'expiration' => 1],
            ['key' => 'zzscreen:2', 'value' => serialize(1), 'expiration' => 1],
        ]);

        Livewire::test(PerformanceCacheScreen::class)
            ->assertSeeHtml('data-level="ok"')
            ->assertSee('database')
            ->assertSee('expired row(s)');
    }

    public function test_clearing_gp247_data_moves_its_groups_on_and_keeps_other_cache_keys(): void
    {
        $this->asUser(slugs: ['admin_config']);
        Cache::put('zz_not_gp247', 'kept', 600);
        Cache::put('cache_country', ['VN' => 'Vietnam'], 600);
        $category = gp247_cache_version('category');
        $page = gp247_cache_version('page');

        Livewire::test(PerformanceCacheScreen::class)
            ->call('runAction', 'gp247_data')
            ->assertDispatched('notify', type: 'success');

        $this->assertSame($category + 1, gp247_cache_version('category'));
        $this->assertSame($page + 1, gp247_cache_version('page'));
        $this->assertFalse(Cache::has('cache_country'));
        $this->assertSame('kept', Cache::get('zz_not_gp247'), 'no global flush');
    }

    /**
     * Run what the request deferred until after its response (the rebuild button).
     *
     * @return void
     */
    private function runDeferred(): void
    {
        app(\Illuminate\Support\Defer\DeferredCallbackCollection::class)->invoke();
    }

    /**
     * Point the config / route cache files at a temporary folder for one test, so the test never
     * touches the cache files of the application that runs it.
     *
     * @param callable $test Receives the config and route cache paths.
     * @return void
     */
    private function withTemporaryCachePaths(callable $test): void
    {
        // WHY relative to the base path: Laravel treats only paths starting with / or \ as absolute,
        // so a Windows temp path (C:\...) would be prefixed with the base path.
        $relative = 'storage/framework/testing/gp247_cache_screen_' . bin2hex(random_bytes(4));
        $dir = base_path($relative);
        File::ensureDirectoryExists($dir);
        $paths = ['APP_CONFIG_CACHE' => $relative . '/config.php', 'APP_ROUTES_CACHE' => $relative . '/routes.php'];
        foreach ($paths as $key => $path) {
            putenv($key . '=' . $path);
            $_ENV[$key] = $_SERVER[$key] = $path;
        }
        try {
            $test(base_path($paths['APP_CONFIG_CACHE']), base_path($paths['APP_ROUTES_CACHE']));
        } finally {
            foreach (array_keys($paths) as $key) {
                putenv($key);
                unset($_ENV[$key], $_SERVER[$key]);
            }
            File::deleteDirectory($dir);
        }
    }

    public function test_rebuilding_clears_compiled_views_and_turns_on_no_cache_the_site_does_not_use(): void
    {
        $this->asUser(slugs: ['admin_config']);
        $this->withTemporaryCachePaths(function (string $config, string $routes) {
            $this->assertSame($config, app()->getCachedConfigPath(), 'the test cache path is the one the app uses');
            File::ensureDirectoryExists(config('view.compiled'));
            $stale = config('view.compiled') . '/zz_performance_cache_stale.php';
            File::put($stale, '<?php /* stale */');

            Livewire::test(PerformanceCacheScreen::class)
                ->call('runAction', 'rebuild')
                ->assertDispatched('notify', type: 'success');
            $this->assertFileExists($stale, 'nothing is rebuilt before the response');
            $this->runDeferred();

            $this->assertFileDoesNotExist($stale);
            $this->assertFileDoesNotExist($config);
            $this->assertFileDoesNotExist($routes);
        });
    }

    public function test_rebuilding_a_config_cache_runs_after_the_response_and_keeps_the_process_on_its_own_application(): void
    {
        $this->asUser(slugs: ['admin_config']);
        $this->withTemporaryCachePaths(function (string $config) {
            File::put($config, '<?php return [];');
            $app = app();
            $this->assertSame($config, $app->getCachedConfigPath(), 'the test cache path is the one the app uses');

            Livewire::test(PerformanceCacheScreen::class)
                ->call('runAction', 'rebuild')
                ->assertDispatched('notify', type: 'success');
            $this->runDeferred();

            $this->assertFileExists($config, 'the config cache the site used is built again');
            $this->assertSame($app, app(), 'config:cache must not leave its own application as the container');
            $this->assertSame($app, \Illuminate\Support\Facades\Facade::getFacadeApplication());
        });
    }

    public function test_a_key_that_could_break_out_of_the_button_is_not_registered(): void
    {
        $this->asUser(slugs: ['admin_config']);
        config(['gp247-config.admin.cache_actions' => ["zz');alert(1);('" => ['label' => 'zz', 'class' => ZzRecordingCacheAction::class]]]);

        Livewire::test(PerformanceCacheScreen::class)->assertDontSeeHtml('alert(1)');
    }

    public function test_an_action_registered_by_another_package_is_shown_and_runs(): void
    {
        $this->asUser(slugs: ['admin_config']);
        config(['gp247-config.admin.cache_actions.zz_extra' => ['label' => 'zz.extra', 'class' => ZzRecordingCacheAction::class, 'sort' => 50]]);

        Livewire::test(PerformanceCacheScreen::class)
            ->assertSeeHtml('data-testid="admin-shell-cache-action-zz_extra"')
            ->call('runAction', 'zz_extra')
            ->assertDispatched('notify', type: 'success');

        $this->assertSame(1, ZzRecordingCacheAction::$runs);
    }

    public function test_a_registered_class_that_does_not_exist_shows_no_button(): void
    {
        $this->asUser(slugs: ['admin_config']);
        config(['gp247-config.admin.cache_actions.zz_missing' => ['label' => 'zz.missing', 'class' => 'Zz\\Missing\\Action']]);

        Livewire::test(PerformanceCacheScreen::class)
            ->assertDontSeeHtml('data-testid="admin-shell-cache-action-zz_missing"')
            ->assertSeeHtml('data-testid="admin-shell-cache-action-gp247_data"');
    }

    public function test_a_failing_action_reports_a_plain_message_and_the_screen_keeps_working(): void
    {
        $this->asUser(slugs: ['admin_config']);
        config(['gp247-config.admin.cache_actions.zz_fail' => ['label' => 'zz.fail', 'class' => ZzFailingCacheAction::class]]);

        Livewire::test(PerformanceCacheScreen::class)
            ->call('runAction', 'zz_fail')
            ->assertDispatched('notify', fn (string $name, array $params) => ($params['type'] ?? '') === 'error'
                && !str_contains((string) ($params['message'] ?? ''), '/secret/path'))
            ->assertSeeHtml('data-testid="admin-shell-cache-status"');
    }

    public function test_an_unknown_action_key_runs_nothing(): void
    {
        $this->asUser(slugs: ['admin_config']);

        Livewire::test(PerformanceCacheScreen::class)
            ->call('runAction', ZzRecordingCacheAction::class)
            ->assertDispatched('notify', type: 'error');

        $this->assertSame(0, ZzRecordingCacheAction::$runs);
    }

    public function test_an_admin_who_may_only_view_cannot_run_an_action(): void
    {
        $this->asUser(viewAll: true);

        $component = Livewire::test(PerformanceCacheScreen::class);

        $this->assertDenied(fn () => $component->call('runAction', 'gp247_data'));
    }

    public function test_an_admin_without_the_permission_cannot_open_the_screen(): void
    {
        $this->asUser(slugs: ['admin_user']);

        $this->assertDenied(fn () => Livewire::test(PerformanceCacheScreen::class));
    }

    public function test_only_the_pressed_button_waits_and_shows_that_it_is_running(): void
    {
        $this->asUser(slugs: ['admin_config']);
        config(['gp247-config.admin.cache_actions.zz_extra' => ['label' => 'zz.extra', 'class' => ZzRecordingCacheAction::class, 'sort' => 50]]);

        $html = Livewire::test(PerformanceCacheScreen::class)->html();

        foreach (['gp247_data', 'rebuild', 'zz_extra'] as $key) {
            $this->assertSame(1, preg_match(
                '/<button\b[^>]*data-testid="admin-shell-cache-action-' . $key . '"[^>]*>(.*?)<\/button>/s',
                $html,
                $button
            ), 'button ' . $key);
            $target = 'wire:target="runAction(\'' . $key . '\')"';
            // WHY: without a target, Livewire disables every button while any one of them runs.
            $this->assertStringContainsString($target, $button[0], 'button ' . $key . ' waits only for its own action');
            $this->assertMatchesRegularExpression(
                '/<i\b[^>]*fa-spin[^>]*wire:loading[^>]*' . preg_quote($target, '/') . '|<i\b[^>]*wire:loading[^>]*' . preg_quote($target, '/') . '[^>]*fa-spin/s',
                $button[1],
                'button ' . $key . ' shows that it is running'
            );
        }
    }

    public function test_the_screen_has_no_lookup_list_cache_settings(): void
    {
        $this->asUser(slugs: ['admin_config']);

        // The lookup lists follow the cache driver; there is nothing for the owner to set.
        Livewire::test(PerformanceCacheScreen::class)
            ->assertDontSeeHtml('data-testid="admin-shell-cache-lookup"')
            ->assertDontSeeHtml('values.cache_status');
    }
}

/**
 * Test double: counts its runs.
 */
class ZzRecordingCacheAction implements CacheAction
{
    public static int $runs = 0;

    /**
     * @return void
     */
    public function run(): void
    {
        self::$runs++;
    }
}

/**
 * Test double: always fails with an internal detail that must not reach the screen.
 */
class ZzFailingCacheAction implements CacheAction
{
    /**
     * @return void
     */
    public function run(): void
    {
        throw new \RuntimeException('cannot write /secret/path/bootstrap/cache');
    }
}
