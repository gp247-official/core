<?php

namespace GP247\Core\Tests\Unit\Compat;

use GP247\Core\Mail\SmtpHostGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which mail server addresses count as inside the server's own network, whatever the spelling.
 *
 * @aidlc-unit compat-foundation
 */
class SmtpHostGuardTest extends TestCase
{
    /** @return array<int, array{0: string}> */
    public static function inside(): array
    {
        return array_map(fn ($h) => [$h], ['127.0.0.1', '127.1', '0x7f.0.0.1', '2130706433', '017700000001', '0.0.0.0', '10.1.2.3', '192.168.1.5', '172.20.0.2',
            '169.254.169.254', '100.100.100.200', '[::1]', '::ffff:10.0.0.1', '::ffff:7f00:1', 'fe80::1', 'fd00:ec2::254', '64:ff9b::a00:1',
            'localhost', 'LOCALHOST.', 'redis', 'db.internal', 'nas.local', 'mail.localhost', ' 127.0.0.1 ']);
    }

    #[DataProvider('inside')]
    public function test_an_internal_address_is_recognised_without_looking_the_name_up(string $host): void
    {
        $this->assertTrue(SmtpHostGuard::internal($host));
    }

    /** @return array<int, array{0: string}> */
    public static function outside(): array
    {
        return array_map(fn ($h) => [$h], ['', 'smtp.gmail.com', 'email-smtp.us-east-1.amazonaws.com', 'mail.internal-shop.com', '8.8.8.8', '2001:4860:4860::8888', 'smtp.1and1.com']);
    }

    #[DataProvider('outside')]
    public function test_a_public_mail_server_is_accepted(string $host): void
    {
        $this->assertFalse(SmtpHostGuard::internal($host));
    }
}
