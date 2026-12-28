<?php

namespace GP247\Core\Support\Health;

use GP247\Core\AdminShell\Domain\AdminAlertCheck;
use GP247\Core\AdminShell\Infrastructure\AdminAlert;
use GP247\Core\Support\Cache\CacheTablePruner;

/**
 * The cache store must keep data between requests: sign-in limits, locks, confirmation codes
 * and the webhook due marker rely on it. On the `database` driver, also shows how many expired
 * rows are still waiting to be cleaned.
 *
 * @aidlc-unit system-cli
 * @aidlc-story US-CLI-doctor-cache-store
 * @aidlc-adr compat-foundation_cache-table-prune
 */
class CacheStoreCheck implements AdminAlertCheck
{
    /** Expired rows above which the backlog is a warning. */
    public const BACKLOG_WARN = 10000;

    /** @return string */
    public function key(): string
    {
        return 'cache_store';
    }

    /** @return int */
    public function ttl(): int
    {
        return 600;
    }

    /**
     * @return AdminAlert
     */
    public function evaluate(): AdminAlert
    {
        $name = (string) config('cache.default');
        $driver = (string) config('cache.stores.' . $name . '.driver');

        if (in_array($driver, ['array', 'null'], true)) {
            return AdminAlert::critical(
                $this->key(),
                HealthText::t('admin.alerts.cache_store_volatile'),
                "CACHE_STORE uses the '" . $driver . "' driver - set CACHE_STORE=database (or redis)",
                docUrl: HealthText::doc('cache-system', 'system'),
            );
        }

        $volatile = $driver === 'failover' ? $this->volatileFallback((array) config('cache.stores.' . $name . '.stores', [])) : null;
        if ($volatile !== null) {
            return AdminAlert::warning(
                $this->key(),
                HealthText::t('admin.alerts.cache_store_failover', ['store' => $volatile]),
                "CACHE_STORE=" . $name . " falls back to '" . $volatile . "', which forgets everything after the request - replace it with a store that keeps data (database, file, redis)",
                docUrl: HealthText::doc('cache-system', 'system'),
            );
        }

        $expired = CacheTablePruner::expiredCount(self::BACKLOG_WARN + 1);
        if ($expired === null) {
            return AdminAlert::ok($this->key(), HealthText::t('admin.alerts.cache_store_ok'), $driver . ' driver');
        }
        if ($expired > self::BACKLOG_WARN) {
            return AdminAlert::warning(
                $this->key(),
                HealthText::t('admin.alerts.cache_store_backlog', ['count' => number_format(self::BACKLOG_WARN) . '+']),
                'database driver, more than ' . self::BACKLOG_WARN . ' expired row(s) waiting - cleaned up to 500 per hour on requests',
            );
        }

        return AdminAlert::ok($this->key(), HealthText::t('admin.alerts.cache_store_ok'), 'database driver, ' . $expired . ' expired row(s) waiting');
    }

    /**
     * While the main store is down, locks and sign-in limits would live for one request only, and
     * values deleted meanwhile come back with the main store.
     *
     * @param array<int, mixed> $stores Stores of the failover driver, in order.
     * @return string|null Name of the first one that keeps nothing.
     */
    private function volatileFallback(array $stores): ?string
    {
        foreach ($stores as $store) {
            if (is_string($store) && in_array((string) config('cache.stores.' . $store . '.driver'), ['array', 'null'], true)) {
                return $store;
            }
        }

        return null;
    }
}
