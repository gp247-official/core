<?php

namespace GP247\Core\Tests\Feature\SystemCli;

use GP247\Core\Support\Update\HomePageProbe;
use GP247\Core\Support\Update\PendingUpgrades;
use GP247\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * The owner sees what an update would do before running it, and is told when the home page no
 * longer answers after it.
 *
 * @aidlc-unit system-cli
 * @aidlc-story US-CLI-update-check-preview
 */
class UpdatePreviewTest extends TestCase
{
    use DatabaseTransactions;

    private const DROPS_A_COLUMN = '2026_10_27_154124_drop_api_connection_plain_key';

    public function test_the_preview_lists_the_waiting_steps_and_changes_nothing(): void
    {
        DB::table('migrations')->where('migration', self::DROPS_A_COLUMN)->delete();
        $ran = DB::table('migrations')->count();

        $buffer = new BufferedOutput();
        $code = Artisan::call('gp247:update', ['--check' => true, '--json' => true], $buffer);
        $lines = preg_split('/\R/', trim($buffer->fetch()));
        $data = json_decode((string) end($lines), true)['data'];

        $this->assertSame(0, $code);
        $steps = array_column($data['steps'], null, 'name');
        $this->assertTrue($steps[self::DROPS_A_COLUMN]['removes_data']);
        $this->assertSame('core', $steps[self::DROPS_A_COLUMN]['package']);
        $this->assertIsBool($data['backup_ready']);
        $this->assertSame($ran, DB::table('migrations')->count(), 'nothing ran');
    }

    public function test_a_step_already_run_is_not_listed(): void
    {
        $dir = dirname(__DIR__, 3) . '/src/Database/Migrations/upgrade';
        foreach (array_keys(app('migrator')->getMigrationFiles([$dir])) as $name) {
            DB::table('migrations')->updateOrInsert(['migration' => $name], ['batch' => 1]);
        }

        $this->assertSame([], (new PendingUpgrades(['core' => $dir, 'absent' => $dir . '/nowhere']))->all());
    }

    public function test_the_home_page_is_reported_only_when_it_does_not_answer(): void
    {
        Http::fake(['ok.example.com*' => Http::response('hi'), 'broken.example.com*' => Http::response('', 500), 'closed.example.com*' => Http::response('', 503), 'away.example.com*' => fn () => throw new \Illuminate\Http\Client\ConnectionException('refused')]);

        $this->assertNull(HomePageProbe::run('https://ok.example.com')['warning']);
        $this->assertStringContainsString('500', (string) HomePageProbe::run('https://broken.example.com')['warning']);
        $this->assertStringContainsString('maintenance', (string) HomePageProbe::run('https://closed.example.com')['warning']);
        $this->assertStringContainsString('Could not open', (string) HomePageProbe::run('https://away.example.com')['warning']);
        $this->assertFalse(HomePageProbe::run('')['checked']);
    }
}
