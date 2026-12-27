<?php

namespace GP247\Core\Support;

/**
 * Runs work once the answer has left for the browser.
 *
 * Used where the time an answer takes would tell something: "forgot password" sends a mail only
 * when the account exists. No queue worker is needed. (With PHP running inside Apache the
 * connection may stay open until the work ends; the answer itself is still the same.)
 *
 * @aidlc-unit compat-foundation
 * @aidlc-story US-CMP-account-probe-protection
 */
final class AfterResponse
{
    /**
     * @param callable $work Its failure is reported, never shown.
     * @return void
     */
    public static function run(callable $work): void
    {
        $done = false;
        // WHY a flag: the application keeps its terminating callbacks, so a process serving
        // several requests would run this one again.
        app()->terminating(static function () use ($work, &$done): void {
            if ($done) {
                return;
            }
            $done = true;
            try {
                $work();
            } catch (\Throwable $e) {
                gp247_report($e->getMessage());
            }
        });
    }
}
