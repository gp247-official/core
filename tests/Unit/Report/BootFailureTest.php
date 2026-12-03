<?php

namespace GP247\Core\Tests\Unit\Report;

use GP247\Core\Support\Report\BootFailure;
use PHPUnit\Framework\TestCase;

/**
 * What a web visitor sees when core cannot boot (database unreachable, helpers not loaded).
 */
class BootFailureTest extends TestCase
{
    private const MESSAGE = '#GP247::Pdo_load:: SQLSTATE[HY000] [2002] Connection refused - Line: 66 - File: /var/www/html/vendor/laravel/framework/src/Illuminate/Database/Connectors/Connector.php';

    public function test_the_visitor_page_names_nothing_internal(): void
    {
        $page = BootFailure::page();

        $this->assertStringContainsString('Service temporarily unavailable', $page);
        $this->assertStringNotContainsString('SQLSTATE', $page);
        $this->assertStringNotContainsString('/var/www', $page);
        $this->assertStringNotContainsString('Connector.php', $page);
        $this->assertStringContainsString('noindex', $page);
    }

    public function test_a_debug_page_shows_the_message_escaped(): void
    {
        $page = BootFailure::page('<script>alert(1)</script> ' . self::MESSAGE);

        $this->assertStringContainsString('Connection refused', $page);
        $this->assertStringContainsString('&lt;script&gt;', $page);
        $this->assertStringNotContainsString('<script>', $page);
    }
}
