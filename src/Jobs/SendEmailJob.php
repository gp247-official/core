<?php

namespace GP247\Core\Jobs;

use GP247\Core\Support\Runtime\RuntimeState;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Queued mail delivery.
 *
 * WHY the safety limits: without $tries/$timeout a slow or hanging SMTP server
 * could hold a worker indefinitely and retry forever. Delivery lets exceptions
 * propagate (throwOnError=true) so a genuine failure lands in failed_jobs instead
 * of being swallowed as a false success.
 *
 * @aidlc-unit compat-foundation
 * @aidlc-story US-CMP-mail-delivery-hardening
 * @aidlc-adr compat-foundation_mail-delivery-hardening
 */
class SendEmailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** @var int Max attempts before the job is marked failed. */
    public $tries = 3;

    /** @var int Seconds a single attempt may run before timing out. */
    public $timeout = 30;

    /** @var int Seconds to wait between retries. */
    public $backoff = 60;

    public $view;
    public $dataView;
    public $emailConfig;
    public $attach;

    /**
     * @var string|null Store of the request that queued the mail. Null on a job queued by an
     *                  earlier version (unserialize keeps this default): it is sent as before.
     */
    public ?string $storeId = null;

    /** @var string|null Language of the request that queued the mail. */
    public ?string $locale = null;

    /**
     * Create a new job instance, remembering the store and language of the request queueing it.
     *
     * WHY: a worker has no request, so it would otherwise send every mail as the root store and
     * in the default language. Only the two codes travel on the queue, never the mail settings.
     *
     * @param string $view
     * @param array  $dataView
     * @param array  $emailConfig
     * @param array  $attach
     *
     * @aidlc-unit compat-foundation
     * @aidlc-story US-CMP-queued-mail-store-context
     */
    public function __construct($view, array $dataView = [], array $emailConfig = [], array $attach = [])
    {
        $this->view = $view;
        $this->dataView = $dataView;
        $this->emailConfig = $emailConfig;
        $this->attach = $attach;
        $storeId = (string) config('app.storeId', '');
        $this->storeId = $storeId !== '' ? $storeId : null;
        $locale = (string) app()->getLocale();
        $this->locale = $locale !== '' ? $locale : null;
    }

    /**
     * Send the mail as the store and in the language of the request that queued it.
     *
     * @return void
     *
     * @aidlc-unit compat-foundation
     * @aidlc-story US-CMP-queued-mail-store-context, US-CMP-mail-delivery-hardening
     * @aidlc-adr compat-foundation_worker-runtime-refresh
     */
    public function handle()
    {
        RuntimeState::forStore(
            $this->storeId,
            $this->locale,
            fn () => gp247_mail_process_send($this->view, $this->dataView, $this->emailConfig, $this->attach, true)
        );
    }
}
