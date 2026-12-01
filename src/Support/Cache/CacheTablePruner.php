<?php

namespace GP247\Core\Support\Cache;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Removes expired rows of the `database` cache table, a small batch at a time, at most once an
 * hour, after the response — no cron.
 *
 * WHY: Laravel's database cache store only deletes an expired row when that exact key is read
 * again. Version-bumped keys (category/page/sitemap caches) and hash keys (sign-in throttles,
 * error reports, address options) are never read again, so the table would grow forever.
 *
 * @aidlc-unit compat-foundation
 * @aidlc-story US-CMP-cache-table-prune
 * @aidlc-adr compat-foundation_cache-table-prune
 */
final class CacheTablePruner
{
    /** Cache key that limits pruning to one run per period for the whole site. */
    public const LOCK = 'gp247:cache-prune';

    /** Seconds between two runs. */
    public const EVERY_SECONDS = 3600;

    /** Rows removed at most per run (500 keys + 1 binding stays under the 999 bindings of old SQLite). */
    public const BATCH = 500;

    /** One request in ODDS asks for the hourly lock — the lock check is itself a query on the database driver. */
    public const ODDS = 20;

    /**
     * Prune one batch when this request is drawn, the default cache store is the database driver
     * and no run happened in the last period. Never throws.
     *
     * @param int $odds One request in $odds is drawn (1 = every request).
     * @return int Rows removed.
     */
    public static function pruneIfDue(int $odds = self::ODDS): int
    {
        try {
            // WHY draw first: without it every request pays one cache-table query for the lock check.
            if (random_int(1, max(1, $odds)) !== 1 || self::databaseStore() === null || !Cache::add(self::LOCK, 1, self::EVERY_SECONDS)) {
                return 0;
            }

            return self::prune();
        } catch (\Throwable $e) {
            function_exists('gp247_report') ? gp247_report($e) : report($e);

            return 0;
        }
    }

    /**
     * Remove up to $batch expired rows (oldest expiry first). Rows without expiry (`forever`)
     * and live rows are kept.
     *
     * @param int $batch Rows at most.
     * @return int Rows removed; 0 when the default store is not the database driver.
     */
    public static function prune(int $batch = self::BATCH): int
    {
        $table = self::table();
        if ($table === null) {
            return 0;
        }
        $now = time();
        // WHY select then delete by key: DELETE ... LIMIT is not portable (PostgreSQL, SQLite).
        $keys = (clone $table)->where('expiration', '<=', $now)->orderBy('expiration')->limit($batch)->pluck('key')->all();
        if ($keys === []) {
            return 0;
        }

        // WHY repeat the expiry condition: a key written again between the two queries is live.
        return (clone $table)->whereIn('key', $keys)->where('expiration', '<=', $now)->delete();
    }

    /**
     * Expired rows waiting, counted up to $cap (null when the store is not the database driver).
     *
     * @param int $cap Stop counting after this many rows.
     * @return int|null
     */
    public static function expiredCount(int $cap): ?int
    {
        $table = self::table();
        if ($table === null) {
            return null;
        }

        return (int) $table->getConnection()->query()->fromSub(
            $table->select('key')->where('expiration', '<=', time())->limit($cap),
            'expired'
        )->count();
    }

    /**
     * Configuration of the default cache store when it uses the database driver.
     *
     * @return array<string, mixed>|null
     */
    public static function databaseStore(): ?array
    {
        $store = config('cache.stores.' . config('cache.default'));

        return is_array($store) && ($store['driver'] ?? null) === 'database' ? $store : null;
    }

    /**
     * @return \Illuminate\Database\Query\Builder|null
     */
    private static function table()
    {
        $store = self::databaseStore();
        if ($store === null) {
            return null;
        }

        return DB::connection($store['connection'] ?? null)->table($store['table'] ?? 'cache');
    }
}
