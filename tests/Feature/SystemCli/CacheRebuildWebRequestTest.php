<?php

namespace GP247\Core\Tests\Feature\SystemCli;

use GP247\Core\Tests\TestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Rebuilding the framework caches never leaves a web request on a second application: in a web
 * request the config / route caches are rebuilt after the response, on the command line right
 * away, and the process always ends on its own application. A cache the site uses that could not
 * be built again is reported as a failure by gp247:cache-rebuild.
 *
 * Cache files live in a temporary folder for each test (APP_CONFIG_CACHE / APP_ROUTES_CACHE), so
 * the application that runs the tests keeps its own files.
 *
 * @aidlc-unit system-cli
 * @aidlc-story US-CLI-003
 * @aidlc-adr system-cli_cache-rebuild-scope
 */
#[Group('serial')]
class CacheRebuildWebRequestTest extends TestCase
{
    /** Stand-in for the config cache file of a site that uses one. */
    private const STALE_CONFIG = '<?php return [];';

    /**
     * @param callable $test Receives the config cache path and the path of a stale compiled view.
     * @return void
     */
    private function withConfigCache(callable $test): void
    {
        // WHY relative to the base path: Laravel treats only paths starting with / or \ as absolute.
        $relative = 'storage/framework/testing/gp247_rebuild_' . bin2hex(random_bytes(4));
        File::ensureDirectoryExists(base_path($relative));
        $keys = ['APP_CONFIG_CACHE' => $relative . '/config.php', 'APP_ROUTES_CACHE' => $relative . '/routes.php'];
        foreach ($keys as $key => $path) {
            putenv($key . '=' . $path);
            $_ENV[$key] = $_SERVER[$key] = $path;
        }
        $config = base_path($keys['APP_CONFIG_CACHE']);
        File::put($config, self::STALE_CONFIG);
        File::ensureDirectoryExists(config('view.compiled'));
        $view = config('view.compiled') . '/zz_rebuild_web_stale.php';
        File::put($view, '<?php /* stale */');
        try {
            $this->assertSame($config, app()->getCachedConfigPath());
            $test($config, $view);
        } finally {
            foreach (array_keys($keys) as $key) {
                putenv($key);
                unset($_ENV[$key], $_SERVER[$key]);
            }
            File::deleteDirectory(base_path($relative));
            File::delete($view);
        }
    }

    /**
     * Run the test as if the process served a web request.
     *
     * @param callable $test
     * @return void
     */
    private function asWebRequest(callable $test): void
    {
        $property = new \ReflectionProperty(app(), 'isRunningInConsole');
        $before = $property->getValue(app());
        $property->setValue(app(), false);
        try {
            $test();
        } finally {
            $property->setValue(app(), $before);
        }
    }

    /**
     * @return void
     */
    private function runDeferred(): void
    {
        app(\Illuminate\Support\Defer\DeferredCallbackCollection::class)->invoke();
    }

    /**
     * @param string $command
     * @return array{code: int, data: array}
     */
    private function runJson(string $command): array
    {
        $buffer = new BufferedOutput();
        $code = Artisan::call($command, ['--json' => true], $buffer);
        $envelope = [];
        foreach (array_reverse(array_filter(array_map('trim', explode("\n", $buffer->fetch())), 'strlen')) as $line) {
            $decoded = json_decode($line, true);
            if (is_array($decoded) && array_key_exists('ok', $decoded)) {
                $envelope = $decoded;
                break;
            }
        }

        return ['code' => $code, 'data' => $envelope];
    }

    public function test_in_a_web_request_views_are_cleared_now_and_the_config_cache_is_rebuilt_after_the_response(): void
    {
        $this->withConfigCache(function (string $config, string $view) {
            $app = app();
            $this->asWebRequest(function () use ($config, $view, $app) {
                $this->assertTrue(gp247_extension_after_update());

                $this->assertFileDoesNotExist($view, 'compiled views are cleared right away');
                $this->assertSame(self::STALE_CONFIG, File::get($config), 'the config cache is not rebuilt in the middle of the request');
                $this->assertSame($app, app());
                $collection = app(\Illuminate\Support\Defer\DeferredCallbackCollection::class);
                $deferred = null;
                for ($i = 0; $i < count($collection); $i++) {
                    if ($collection[$i]->name === 'gp247-cache-rebuild') {
                        $deferred = $collection[$i];
                    }
                }
                $this->assertNotNull($deferred);
                $this->assertTrue($deferred->always, 'the rebuild also runs when the response is an error page');

                $this->runDeferred();
            });

            $this->assertNotSame(self::STALE_CONFIG, File::get($config), 'the config cache is rebuilt after the response');
            $this->assertSame($app, app(), 'the process stays on its own application');
            $this->assertSame($app, Facade::getFacadeApplication());
        });
    }

    public function test_on_the_command_line_the_config_cache_is_rebuilt_at_once_and_the_process_keeps_its_application(): void
    {
        $this->withConfigCache(function (string $config, string $view) {
            $app = app();

            $this->assertTrue(gp247_extension_after_update());

            $this->assertNotSame(self::STALE_CONFIG, File::get($config));
            $this->assertFileDoesNotExist($view);
            $this->assertSame($app, app(), 'config:cache must not leave its own application as the container');
            $this->assertSame($app, Facade::getFacadeApplication());
            $this->assertSame($app['db'], \Illuminate\Database\Eloquent\Model::getConnectionResolver(), 'models keep the connections of this process');
            $this->assertSame($app['events'], \Illuminate\Database\Eloquent\Model::getEventDispatcher());
        });
    }

    public function test_cache_rebuild_fails_when_a_cache_the_site_uses_cannot_be_built_again(): void
    {
        $this->withConfigCache(function (string $config) {
            // Stand-in for a host where config:cache fails (unwritable folder, closure in config).
            Artisan::command('config:cache', function () {
                throw new \RuntimeException('cannot write the config cache');
            });

            $result = $this->runJson('gp247:cache-rebuild');

            $this->assertNotSame(0, $result['code']);
            $this->assertFalse($result['data']['ok'] ?? true);
            $this->assertSame('cache_rebuild_failed', $result['data']['error']['code'] ?? null);

            File::put($config, self::STALE_CONFIG);
            $this->assertFalse(gp247_extension_after_update(), 'the helper reports the failure without throwing');
        });
    }

    public function test_the_update_command_warns_but_still_succeeds_when_the_cache_step_fails(): void
    {
        // Checked on the source: running gp247:update in-process would run the real upgrade chain.
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Commands/UpdateAll.php');

        $this->assertMatchesRegularExpression("/runArtisan\\('gp247:cache-rebuild'\\)\\s*!==\\s*Command::SUCCESS/", $source);
        $this->assertStringNotContainsString("'cache_rebuild_failed'", $source, 'the update does not fail on the cache step');
    }
}
