<?php

namespace GP247\Core\Tests\Feature\Compat;

use GP247\Core\CoreServiceProvider;
use GP247\Core\Jobs\SendEmailJob;
use GP247\Core\Models\AdminConfig;
use GP247\Core\Models\AdminLanguage;
use GP247\Core\Models\AdminStore;
use GP247\Core\Models\Languages;
use GP247\Core\Tests\TestCase;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Mockery;

/**
 * A mail put on the queue by a store is sent by the worker as that store and in the language
 * of the request that queued it — the same result as sending it inside the request.
 *
 * The worker is simulated in one process: the job is built in the context of a child store
 * (as the request does), the process then goes back to the root store (as a worker without a
 * request does), the event the worker fires before each job is dispatched and the job is run.
 * The message is caught just before the transport and cancelled, so no network is used.
 *
 * @aidlc-unit compat-foundation
 * @aidlc-story US-CMP-queued-mail-store-context
 * @aidlc-adr compat-foundation_worker-runtime-refresh
 */
class QueuedMailStoreContextTest extends TestCase
{
    use DatabaseTransactions;

    private const VIEW = 'zzqueuedmail::mail';

    /** @var string */
    private string $childId;

    /** @var string Directory of the test mail view. */
    private string $viewDir;

    /** @var string Language of the request that queues the mail. */
    private string $requestLocale;

    /** @var string Language the worker runs with. */
    private string $workerLocale;

    /** @var array<string, mixed>|null What the mailer saw when the message was handed to it. */
    private ?array $sent = null;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'https://shop.example']);
        // WHY a view of its own: the link must be built while the mail renders (as a layout's
        // home link is), not taken from data the request built before queueing.
        $this->viewDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zzqueuedmail-' . uniqid();
        mkdir($this->viewDir);
        file_put_contents($this->viewDir . DIRECTORY_SEPARATOR . 'mail.blade.php',
            '<a href="{{ url(\'/zz-home\') }}">{{ $title }}</a><p>{{ gp247_language_render(\'email.msg_goodbye\') }}</p>');
        view()->addNamespace('zzqueuedmail', $this->viewDir);
        $this->setRow('Plugins', 'MultiStore', GP247_STORE_ID_GLOBAL, '1');
        $this->setRow('smtp_config', 'smtp_mode', GP247_STORE_ID_GLOBAL, '1');
        $this->setSmtp(GP247_STORE_ID_ROOT, 'smtp-root.example.com', 'root@shop.example', 'Root Shop');

        $this->childId = (string) AdminStore::create([
            'language' => 'en', 'currency' => 'USD', 'template' => 'GP247Front',
            'code' => 'qm' . substr(uniqid(), -10), 'domain' => 'store2.example', 'status' => 1,
        ])->id;
        $this->setSmtp($this->childId, 'smtp-child.example.com', 'child@store2.example', 'Child Shop');

        [$this->workerLocale, $this->requestLocale] = $this->twoActiveLanguages();
        $this->setGoodbye($this->workerLocale, 'ZZ goodbye of the worker language');
        $this->setGoodbye($this->requestLocale, 'ZZ goodbye of the request language');
        $this->forgetMemo();

        Event::listen(MessageSending::class, function (MessageSending $event) {
            $this->sent = [
                'transport' => (string) Mail::mailer()->getSymfonyTransport(),
                'from' => $event->message->getFrom()[0]->getAddress(),
                'html' => (string) $event->message->getHtmlBody(),
            ];

            return false; // WHY: cancel before the transport — no SMTP connection in tests.
        });
    }

    protected function tearDown(): void
    {
        $this->forgetMemo();
        app()->setLocale((string) config('app.locale'));
        @unlink($this->viewDir . DIRECTORY_SEPARATOR . 'mail.blade.php');
        @rmdir($this->viewDir);
        parent::tearDown();
    }

    /**
     * Write one admin_config row in place, behind the process memo.
     *
     * @param string     $group
     * @param string     $key
     * @param string|int $storeId
     * @param string     $value
     * @return void
     */
    private function setRow(string $group, string $key, $storeId, string $value): void
    {
        $existing = AdminConfig::where('key', $key)->where('store_id', $storeId)->value('group');
        AdminConfig::setConfigValue($existing !== null ? (string) $existing : $group, $key, $storeId, $value);
    }

    /**
     * @param string $storeId
     * @param string $host
     * @param string $from
     * @param string $name
     * @return void
     */
    private function setSmtp(string $storeId, string $host, string $from, string $name): void
    {
        foreach (['smtp_host' => $host, 'smtp_port' => '587', 'smtp_security' => 'tls', 'smtp_user' => 'user-' . $storeId,
            'smtp_password' => 'pw', 'smtp_from' => $from, 'smtp_name' => $name] as $key => $value) {
            $this->setRow('smtp_config', $key, $storeId, $value);
        }
    }

    /**
     * Two active languages: [the one the worker runs with, another one for the request].
     *
     * @return array{0: string, 1: string}
     */
    private function twoActiveLanguages(): array
    {
        $worker = (string) config('app.locale');
        AdminLanguage::forgetMemo();
        $other = AdminLanguage::getListActive()->keys()->map(fn ($c) => (string) $c)->first(fn ($c) => $c !== $worker);
        if ($other === null) {
            $other = 'zq';
            DB::connection(GP247_DB_CONNECTION)->table(GP247_DB_PREFIX . 'admin_language')->insert([
                'name' => 'ZZ language', 'code' => $other, 'icon' => '', 'status' => 1, 'rtl' => 0, 'sort' => 99,
            ]);
        }

        return [$worker, $other];
    }

    /**
     * @param string $locale
     * @param string $text
     * @return void
     */
    private function setGoodbye(string $locale, string $text): void
    {
        DB::connection(GP247_DB_CONNECTION)->table(GP247_DB_PREFIX . 'languages')->updateOrInsert(
            ['code' => 'email.msg_goodbye', 'location' => $locale],
            ['text' => $text, 'position' => 'email']
        );
    }

    /**
     * @return void
     */
    private function forgetMemo(): void
    {
        AdminConfig::forgetMemo();
        AdminStore::forgetMemo();
        AdminLanguage::forgetMemo();
        Languages::forgetMemo();
    }

    /**
     * Build the job the way a request served by $storeId in $locale does.
     *
     * @param string $storeId
     * @param string $locale
     * @return SendEmailJob
     */
    private function queuedBy(string $storeId, string $locale): SendEmailJob
    {
        config(['app.storeId' => $storeId]);
        app()->setLocale($locale);

        return new SendEmailJob(self::VIEW, ['title' => 'ZZ title'], ['to' => 'customer@example.com', 'subject' => 'ZZ subject']);
    }

    /**
     * Put the process back where a worker without a request is: root store, its own language,
     * then fire the event the worker fires before the job and run the job.
     *
     * @param SendEmailJob $job
     * @return void
     */
    private function runInWorker(SendEmailJob $job): void
    {
        app()->setLocale($this->workerLocale);
        $this->forgetMemo();
        $this->app->getProvider(CoreServiceProvider::class)->bootDefault();
        $this->assertSame((string) GP247_STORE_ID_ROOT, (string) config('app.storeId'), 'a worker without a request runs as the root store');

        $worker = Mockery::mock(Job::class);
        $worker->shouldReceive('payload')->andReturn([]);
        $worker->shouldIgnoreMissing();
        event(new JobProcessing('database', $worker));

        $job->handle();
    }

    public function test_a_mail_queued_by_a_child_store_is_sent_with_that_store_smtp_settings_and_sender_by_the_worker(): void
    {
        $this->runInWorker($this->queuedBy($this->childId, $this->requestLocale));

        $this->assertNotNull($this->sent, 'the mail reached the mailer');
        $this->assertStringContainsString('smtp-child.example.com', $this->sent['transport']);
        $this->assertSame('child@store2.example', $this->sent['from']);
    }

    public function test_a_queued_mail_is_rendered_in_the_language_of_the_request_that_queued_it(): void
    {
        $this->runInWorker($this->queuedBy($this->childId, $this->requestLocale));

        $this->assertStringContainsString('ZZ goodbye of the request language', $this->sent['html']);
        $this->assertStringNotContainsString('ZZ goodbye of the worker language', $this->sent['html']);
    }

    public function test_links_in_a_queued_mail_of_a_child_store_point_to_that_store_domain(): void
    {
        $this->runInWorker($this->queuedBy($this->childId, $this->requestLocale));

        $this->assertStringContainsString('href="https://store2.example/zz-home"', $this->sent['html']);
        $this->assertStringNotContainsString('shop.example', $this->sent['html']);
    }

    public function test_a_mail_queued_before_the_update_without_a_store_is_sent_as_the_root_store(): void
    {
        $job = $this->queuedBy($this->childId, $this->requestLocale);
        // WHY: a job serialized by the previous version has no such properties; unserialize
        // leaves their declared defaults.
        $job->storeId = null;
        $job->locale = null;
        $this->assertNull((new \ReflectionProperty(SendEmailJob::class, 'storeId'))->getDefaultValue());
        $this->assertNull((new \ReflectionProperty(SendEmailJob::class, 'locale'))->getDefaultValue());

        $this->runInWorker($job);

        $this->assertStringContainsString('smtp-root.example.com', $this->sent['transport']);
        $this->assertSame('root@shop.example', $this->sent['from']);
    }

    public function test_a_mail_of_a_store_that_no_longer_exists_is_sent_as_the_root_store(): void
    {
        $job = $this->queuedBy($this->childId, $this->requestLocale);
        AdminStore::where('id', $this->childId)->delete();

        $this->runInWorker($job);

        $this->assertStringContainsString('smtp-root.example.com', $this->sent['transport']);
        $this->assertSame('root@shop.example', $this->sent['from']);
    }

    public function test_after_a_store_mail_the_worker_returns_to_its_own_settings_for_the_next_job(): void
    {
        $urlBefore = url('/');
        $this->runInWorker($this->queuedBy($this->childId, $this->requestLocale));

        $this->assertSame((string) GP247_STORE_ID_ROOT, (string) config('app.storeId'));
        $this->assertSame('smtp-root.example.com', config('mail.mailers.smtp.host'));
        $this->assertSame('root@shop.example', config('mail.from.address'));
        $this->assertSame($this->workerLocale, app()->getLocale());
        $this->assertSame($urlBefore, url('/'));
        $this->assertStringContainsString('smtp-root.example.com', (string) Mail::mailer()->getSymfonyTransport());
    }

    public function test_the_queue_carries_only_the_store_and_language_codes_not_the_mail_settings(): void
    {
        $payload = serialize($this->queuedBy($this->childId, $this->requestLocale));

        $this->assertStringContainsString($this->childId, $payload);
        $this->assertStringNotContainsString('smtp-child.example.com', $payload);
        $this->assertStringNotContainsString('user-' . $this->childId, $payload);
    }
}
