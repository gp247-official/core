<?php

namespace GP247\Core\Support\Runtime;

/**
 * Refreshes what a process keeps from the settings it read at start: the per-process memo of
 * models and the runtime configuration that CoreServiceProvider::bootDefault() writes into
 * config() (mail, sender, store name, log channel).
 *
 * A web request is a new process and never needs this. A long-running queue worker is not:
 * without a refresh it keeps sending mail with the SMTP settings it loaded at start. Core calls
 * refresh() before each job taken from a queue (not for a job run inside the request — sync or
 * deferred); packages register their own memo reset with registerMemo().
 *
 * @aidlc-unit compat-foundation
 * @aidlc-story US-CMP-worker-runtime-refresh
 * @aidlc-adr compat-foundation_worker-runtime-refresh
 */
final class RuntimeState
{
    /**
     * The configuration keys bootDefault() writes — and only those, so keys another provider or
     * plugin set (another mailer, another log channel option) are never touched.
     */
    private const RUNTIME_KEYS = [
        'app.storeId',
        'app.name',
        'logging.default',
        'logging.channels.daily.path',
        'logging.channels.daily.permission',
        'logging.channels.slack.url',
        'mail.default',
        'mail.mailers.smtp.scheme',
        'mail.mailers.smtp.host',
        'mail.mailers.smtp.port',
        'mail.mailers.smtp.encryption',
        'mail.mailers.smtp.username',
        'mail.mailers.smtp.password',
        'mail.from.address',
        'mail.from.name',
    ];

    /** @var array<string, callable> Memo resets, keyed by name. */
    private static array $memos = [];

    /** @var array<string, mixed>|null File configuration of RUNTIME_KEYS, taken before the first bootDefault(). */
    private static ?array $snapshot = null;

    /**
     * Register a function that forgets a per-process memo. A name registered twice is replaced.
     *
     * @param string   $name   Unique name, e.g. "core.config".
     * @param callable $forget Resets the memo; must not read the database.
     * @return void
     */
    public static function registerMemo(string $name, callable $forget): void
    {
        self::$memos[$name] = $forget;
    }

    /**
     * Keep the file configuration of the runtime keys, before bootDefault() overwrites them.
     * Called once per application boot.
     *
     * @return void
     */
    public static function snapshot(): void
    {
        self::$snapshot = self::current();
    }

    /**
     * Forget every registered memo, put the runtime keys back to the file configuration, apply
     * the database settings again and drop the mailers built with the old settings.
     *
     * Never throws. When applying the settings fails, the runtime keys go back to the values the
     * process was running with (not the file configuration) and the built mailers are kept.
     *
     * @param callable $reapply Re-applies the database settings (CoreServiceProvider::bootDefault()).
     * @return void
     */
    public static function refresh(callable $reapply): void
    {
        foreach (self::$memos as $forget) {
            self::attempt($forget);
        }

        $running = self::current();
        try {
            if (self::$snapshot !== null) {
                // WHY restore first: bootDefault() only writes SMTP keys when SMTP mode is on, so
                // turning it off must bring back the file values, not keep the last SMTP ones.
                config(self::$snapshot);
            }
            $reapply();
        } catch (\Throwable $e) {
            // WHY: a job sent with the file mailer (log / localhost) "succeeds" and the mail is lost.
            config($running);
            self::report($e);

            return;
        }

        self::attempt(static function (): void {
            if (app()->resolved('mail.manager')) {
                app('mail.manager')->forgetMailers();
            }
        });
    }

    /**
     * Forget registrations and the snapshot (tests).
     *
     * @return void
     */
    public static function reset(): void
    {
        self::$memos = [];
        self::$snapshot = null;
    }

    /**
     * @return array<string, mixed> Current values of the runtime keys.
     */
    private static function current(): array
    {
        $values = [];
        foreach (self::RUNTIME_KEYS as $key) {
            $values[$key] = config($key);
        }

        return $values;
    }

    /**
     * @param callable $step
     * @return void
     */
    private static function attempt(callable $step): void
    {
        try {
            $step();
        } catch (\Throwable $e) {
            self::report($e);
        }
    }

    /**
     * @param \Throwable $e
     * @return void
     */
    private static function report(\Throwable $e): void
    {
        function_exists('gp247_report') ? gp247_report($e) : report($e);
    }
}
