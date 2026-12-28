<?php

namespace GP247\Core\Tests\Feature\SystemCli;

use GP247\Core\Console\GP247Command;
use GP247\Core\Tests\TestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/** Runs a nested `migrate` the way every update command does. */
class Gp247LockWaitStub extends GP247Command
{
    protected $signature = 'gp247:zz-lock-wait';

    /** @var string|null Error the fake `migrate` raises. */
    public static ?string $error = null;

    /** @var int|null Limit in force while `migrate` ran. */
    public static ?int $seen = null;

    public function call($command, array $arguments = [])
    {
        self::$seen = self::limit();
        if (self::$error !== null) {
            throw new \RuntimeException(self::$error);
        }

        return 0;
    }

    public static function limit(): int
    {
        return (int) DB::connection(GP247_DB_CONNECTION)->selectOne('SELECT @@SESSION.lock_wait_timeout AS t')->t;
    }

    protected function handleGp247(): int
    {
        return $this->runArtisan('migrate', ['--force' => true]);
    }
}

/**
 * An update gives up on a busy table instead of making the whole site wait behind it.
 *
 * @aidlc-unit system-cli
 * @aidlc-story US-CLI-update-lock-wait
 */
class MigrationLockWaitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!in_array(DB::connection(GP247_DB_CONNECTION)->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('MySQL / MariaDB only.');
        }
        Gp247LockWaitStub::$error = Gp247LockWaitStub::$seen = null;
        Artisan::registerCommand(new Gp247LockWaitStub);
    }

    public function test_a_migration_waits_a_minute_at_most_and_the_connection_gets_its_limit_back(): void
    {
        $before = Gp247LockWaitStub::limit();

        $this->assertSame(0, Artisan::call('gp247:zz-lock-wait'));

        $this->assertSame(60, Gp247LockWaitStub::$seen);
        $this->assertSame($before, Gp247LockWaitStub::limit());
    }

    public function test_a_busy_table_is_explained_and_still_fails(): void
    {
        $before = Gp247LockWaitStub::limit();
        Gp247LockWaitStub::$error = 'SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction';

        $code = null;
        try {
            $code = Artisan::call('gp247:zz-lock-wait');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('1205', $e->getMessage());
        }

        $this->assertNotSame(0, $code);
        $this->assertStringContainsString('run the same command again', Artisan::output());
        $this->assertSame($before, Gp247LockWaitStub::limit());
    }
}
