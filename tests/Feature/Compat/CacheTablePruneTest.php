<?php

namespace GP247\Core\Tests\Feature\Compat;

use GP247\Core\Support\Cache\CacheTablePruner;
use GP247\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;

/**
 * A site on the `database` cache driver removes expired cache rows on its own, a small batch
 * at a time, at most once an hour — Laravel only removes an expired row when that exact key
 * is read again, so version-bumped and hash keys would stay forever.
 *
 * @aidlc-unit compat-foundation
 * @aidlc-story US-CMP-cache-table-prune
 * @aidlc-adr compat-foundation_cache-table-prune
 */
class CacheTablePruneTest extends TestCase
{
    use DatabaseTransactions;

    /** Very old expiry so these rows come first in an expiry-ordered batch. */
    private const LONG_AGO = 1;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'database']);
    }

    /**
     * @return \Illuminate\Database\Query\Builder
     */
    private function table()
    {
        $store = config('cache.stores.database');

        return DB::connection($store['connection'] ?? null)->table($store['table'] ?? 'cache');
    }

    /**
     * @param string $key
     * @param int    $expiration
     * @return void
     */
    private function row(string $key, int $expiration): void
    {
        $this->table()->insert(['key' => $key, 'value' => serialize(1), 'expiration' => $expiration]);
    }

    /**
     * @return array<int, string>
     */
    private function zzKeys(): array
    {
        return $this->table()->where('key', 'like', 'zzprune:%')->orderBy('key')->pluck('key')->all();
    }

    /**
     * @return void
     */
    public function test_expired_cache_rows_are_removed_and_live_rows_are_kept(): void
    {
        $this->row('zzprune:expired', self::LONG_AGO);
        $this->row('zzprune:live', time() + 3600);
        $this->row('zzprune:forever', 9999999999);

        CacheTablePruner::prune();

        $this->assertSame(['zzprune:forever', 'zzprune:live'], $this->zzKeys());
    }

    /**
     * @return void
     */
    public function test_one_run_removes_at_most_one_batch(): void
    {
        foreach (range(1, 5) as $i) {
            $this->row('zzprune:batch-' . $i, self::LONG_AGO);
        }

        $removed = CacheTablePruner::prune(3);

        $this->assertSame(3, $removed);
        $this->assertCount(2, $this->zzKeys());
    }

    /**
     * @return void
     */
    public function test_pruning_runs_at_most_once_per_period(): void
    {
        $this->row('zzprune:first', self::LONG_AGO);
        CacheTablePruner::pruneIfDue(1);
        $this->assertSame([], $this->zzKeys());

        $this->row('zzprune:second', self::LONG_AGO);
        CacheTablePruner::pruneIfDue(1);

        $this->assertSame(['zzprune:second'], $this->zzKeys(), 'the second run within the hour must not prune');
    }

    /**
     * Most requests do not touch the cache store at all: only a drawn request asks for the
     * hourly lock (the lock check itself is a query on the database driver).
     *
     * @return void
     */
    public function test_a_request_that_is_not_drawn_queries_nothing(): void
    {
        $this->row('zzprune:not-drawn', self::LONG_AGO);
        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });

        CacheTablePruner::pruneIfDue(PHP_INT_MAX);

        $this->assertSame(0, $queries);
        $this->assertSame(['zzprune:not-drawn'], $this->zzKeys());
    }

    /**
     * @return void
     */
    public function test_nothing_is_pruned_when_the_cache_store_is_not_the_database_driver(): void
    {
        $this->row('zzprune:other-driver', self::LONG_AGO);
        config(['cache.default' => 'array']);

        CacheTablePruner::pruneIfDue(1);

        $this->assertSame(['zzprune:other-driver'], $this->zzKeys());
    }

    /**
     * @return void
     */
    public function test_a_failure_is_reported_and_never_reaches_the_request(): void
    {
        config(['cache.stores.database.table' => 'zz_missing_cache_table']);

        $this->assertSame(0, CacheTablePruner::pruneIfDue(1));
    }
}
