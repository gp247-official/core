<?php

namespace GP247\Core\Tests\Feature\Compat;

use GP247\Core\CoreServiceProvider;
use GP247\Core\Models\AdminConfig;
use GP247\Core\Support\Runtime\RuntimeState;
use GP247\Core\Tests\TestCase;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Mockery;

/**
 * A long-running queue worker handles each job with the settings saved now, not the ones
 * loaded when the worker started: SMTP, sender, store name and language text.
 *
 * The worker is simulated in one process: the settings are applied once (as at worker start),
 * the database rows change behind the process's memo, then the event the worker fires before
 * each job is dispatched.
 *
 * @aidlc-unit compat-foundation
 * @aidlc-story US-CMP-worker-runtime-refresh
 * @aidlc-adr compat-foundation_worker-runtime-refresh
 */
class WorkerRuntimeRefreshTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * Write one admin_config row in place (keeps its group/code), behind the process memo.
     *
     * @param string     $key
     * @param string|int $storeId
     * @param string     $value
     * @return void
     */
    private function setRow(string $key, $storeId, string $value): void
    {
        $group = (string) AdminConfig::where('key', $key)->where('store_id', $storeId)->value('group');
        AdminConfig::setConfigValue($group, $key, $storeId, $value);
    }

    /**
     * Apply the settings the way the worker did when it started.
     *
     * @return void
     */
    private function startWorker(): void
    {
        AdminConfig::forgetMemo();
        $this->app->getProvider(CoreServiceProvider::class)->bootDefault();
    }

    /**
     * Column of admin_store_description that gp247_store_info('name') reads.
     *
     * @return string
     */
    private function storeNameColumn(): string
    {
        $columns = \Illuminate\Support\Facades\Schema::connection(GP247_DB_CONNECTION)
            ->getColumnListing(GP247_DB_PREFIX . 'admin_store_description');

        return in_array('title', $columns, true) ? 'title' : 'name';
    }

    /**
     * Fire the event the worker fires before handling a job.
     *
     * @return void
     */
    private function nextJob(): void
    {
        $job = Mockery::mock(Job::class);
        $job->shouldReceive('payload')->andReturn([]);
        $job->shouldIgnoreMissing();
        event(new JobProcessing('database', $job));
    }

    /**
     * @return void
     */
    public function test_a_queued_mail_is_sent_with_the_smtp_settings_saved_after_the_worker_started(): void
    {
        $this->setRow('smtp_mode', GP247_STORE_ID_GLOBAL, '1');
        $this->setRow('smtp_host', GP247_STORE_ID_ROOT, 'smtp-old.example.com');
        $this->setRow('smtp_from', GP247_STORE_ID_ROOT, 'old@example.com');
        $this->startWorker();
        $this->assertSame('smtp-old.example.com', config('mail.mailers.smtp.host'));
        $mailerAtStart = app('mail.manager')->mailer('smtp');

        $this->setRow('smtp_host', GP247_STORE_ID_ROOT, 'smtp-new.example.com');
        $this->setRow('smtp_from', GP247_STORE_ID_ROOT, 'new@example.com');
        $this->nextJob();

        $this->assertSame('smtp-new.example.com', config('mail.mailers.smtp.host'));
        $this->assertSame('new@example.com', config('mail.from.address'));
        $this->assertNotSame($mailerAtStart, app('mail.manager')->mailer('smtp'), 'the mailer built at start must not be reused');
    }

    /**
     * @return void
     */
    public function test_turning_smtp_mode_off_after_the_worker_started_returns_mail_to_the_file_configuration(): void
    {
        $fileMail = require config_path('mail.php');
        $this->setRow('smtp_mode', GP247_STORE_ID_GLOBAL, '1');
        $this->setRow('smtp_host', GP247_STORE_ID_ROOT, 'smtp-old.example.com');
        $this->startWorker();
        $this->assertSame('smtp', config('mail.default'));

        $this->setRow('smtp_mode', GP247_STORE_ID_GLOBAL, '0');
        $this->nextJob();

        $this->assertSame($fileMail['mailers']['smtp']['host'], config('mail.mailers.smtp.host'));
        $this->assertSame($fileMail['default'], config('mail.default'));
    }

    /**
     * A job run inside the current request (sync / deferred queue) must not reset what the
     * request has set: the store being served, a mailer configured at runtime.
     *
     * @return void
     */
    public function test_a_job_run_inside_the_request_leaves_the_request_settings_untouched(): void
    {
        config(['app.storeId' => 'zz-store-2', 'mail.mailers.zz_runtime' => ['transport' => 'array']]);

        event(new JobProcessing('sync', new SyncJob($this->app, '{"job":"zz","data":[]}', 'sync', 'default')));

        $this->assertSame('zz-store-2', config('app.storeId'));
        $this->assertSame(['transport' => 'array'], config('mail.mailers.zz_runtime'));
    }

    /**
     * When applying the saved settings fails (database hiccup in the worker), the job keeps the
     * settings it was running with — never the file configuration.
     *
     * @return void
     */
    public function test_a_failed_refresh_keeps_the_settings_the_worker_was_running_with(): void
    {
        config(['mail.default' => 'zz-working-smtp', 'mail.mailers.smtp.host' => 'smtp-working.example.com']);

        RuntimeState::refresh(static function (): void {
            throw new \RuntimeException('database went away');
        });

        $this->assertSame('zz-working-smtp', config('mail.default'));
        $this->assertSame('smtp-working.example.com', config('mail.mailers.smtp.host'));
    }

    /**
     * @return void
     */
    public function test_a_queued_mail_uses_the_store_name_and_language_text_saved_after_the_worker_started(): void
    {
        $locale = app()->getLocale();
        $db = DB::connection(GP247_DB_CONNECTION);
        $this->startWorker();
        $this->assertNotSame('', (string) gp247_language_render('admin.alerts.title'));

        $db->table(GP247_DB_PREFIX . 'admin_store_description')
            ->where('store_id', GP247_STORE_ID_ROOT)->where('lang', $locale)->update([$this->storeNameColumn() => 'ZZ Worker Store']);
        $db->table(GP247_DB_PREFIX . 'languages')
            ->where('code', 'admin.alerts.title')->where('location', $locale)->update(['text' => 'ZZ worker text']);
        $this->nextJob();

        $this->assertSame('ZZ Worker Store', config('app.name'));
        $this->assertSame('ZZ worker text', gp247_language_render('admin.alerts.title'));
    }
}
