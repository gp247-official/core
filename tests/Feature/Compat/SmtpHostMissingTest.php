<?php

namespace GP247\Core\Tests\Feature\Compat;

use GP247\Core\CoreServiceProvider;
use GP247\Core\Models\AdminConfig;
use GP247\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;

/**
 * SMTP turned on without a server: mail keeps going out with the mailer of the site.
 *
 * @aidlc-unit compat-foundation
 * @aidlc-story US-CMP-mail-host-missing
 */
class SmtpHostMissingTest extends TestCase
{
    use DatabaseTransactions;

    private function mailerWith(string $host): string
    {
        AdminConfig::where('key', 'smtp_mode')->where('group', 'global')->update(['value' => '1']);
        AdminConfig::where('key', 'smtp_host')->where('store_id', (string) GP247_STORE_ID_ROOT)->update(['value' => $host]);
        AdminConfig::forgetMemo();
        config(['mail.default' => 'array']);
        $this->app->getProvider(CoreServiceProvider::class)->bootDefault((string) GP247_STORE_ID_ROOT);

        return (string) config('mail.default');
    }

    public function test_the_mailer_of_the_site_is_kept_until_a_server_is_entered(): void
    {
        $this->assertSame('array', $this->mailerWith(' '));
        $this->assertSame('smtp', $this->mailerWith('smtp.example.com'));
    }
}
