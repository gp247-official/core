<?php

namespace GP247\Core\Tests\Feature\SystemCli;

use GP247\Core\AdminShell\Infrastructure\AdminAlert;
use GP247\Core\Support\Health\CacheStoreCheck;
use GP247\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Doctor and the dashboard tell the owner when the cache store cannot keep data between
 * requests (locks, sign-in limits and confirmation codes rely on it), and how many expired
 * rows the `database` cache table still holds.
 *
 * @aidlc-unit system-cli
 * @aidlc-story US-CLI-doctor-cache-store
 */
#[Group('serial')]
class DoctorCacheStoreTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * @return array<string, mixed> The doctor row named cache_store, plus the exit code.
     */
    private function doctorRow(): array
    {
        $buffer = new BufferedOutput();
        $code = Artisan::call('gp247:doctor', ['--json' => true], $buffer);
        $data = json_decode(trim($buffer->fetch()), true) ?: [];
        foreach ($data['data']['checks'] ?? [] as $check) {
            if (($check['name'] ?? '') === 'cache_store') {
                return $check + ['exit' => $code];
            }
        }
        $this->fail('doctor printed no cache_store row');
    }

    /**
     * @param int $count
     * @return void
     */
    private function expiredRows(int $count): void
    {
        static $next = 0;
        $store = config('cache.stores.database');
        $table = DB::connection($store['connection'] ?? null)->table($store['table'] ?? 'cache');
        foreach (array_chunk(range($next + 1, $next + $count), 1000) as $chunk) {
            $table->insert(array_map(fn ($i) => ['key' => 'zzdoctor:' . $i, 'value' => serialize(1), 'expiration' => 1], $chunk));
        }
        $next += $count;
    }

    /**
     * @return void
     */
    public function test_doctor_warns_when_the_cache_store_forgets_everything_between_requests(): void
    {
        config(['cache.default' => 'array']);

        $row = $this->doctorRow();

        $this->assertSame('warn', $row['status']);
        $this->assertStringContainsString('CACHE_STORE', $row['detail']);
        $this->assertSame(0, $row['exit'], 'a dashboard alert never changes the doctor exit code');
    }

    /**
     * @return void
     */
    public function test_doctor_warns_when_the_backup_cache_store_forgets_everything(): void
    {
        config(['cache.default' => 'failover', 'cache.stores.failover' => ['driver' => 'failover', 'stores' => ['database', 'array']]]);
        $this->assertSame(['warn', true], [$this->doctorRow()['status'], str_contains($this->doctorRow()['detail'], "'array'")]);

        config(['cache.stores.failover.stores' => ['database', 'file']]);
        $this->assertNotSame('warn', $this->doctorRow()['status'], 'two stores that keep data are fine');
    }

    /**
     * @return void
     */
    public function test_doctor_reports_the_backlog_of_expired_cache_rows(): void
    {
        config(['cache.default' => 'database']);
        $this->expiredRows(3);
        $this->assertSame('pass', $this->doctorRow()['status']);

        $this->expiredRows(10001);
        $row = $this->doctorRow();

        $this->assertSame('warn', $row['status']);
        $this->assertStringContainsString('expired', $row['detail']);
    }

    /**
     * @return void
     */
    public function test_the_dashboard_alert_and_doctor_report_the_same_result(): void
    {
        foreach (['array' => AdminAlert::CRITICAL, 'database' => null] as $store => $level) {
            config(['cache.default' => $store]);
            $alert = (new CacheStoreCheck)->evaluate();
            $row = $this->doctorRow();

            if ($level !== null) {
                $this->assertSame($level, $alert->level);
            }
            $this->assertSame($alert->passed() ? 'pass' : 'warn', $row['status']);
        }
    }
}
