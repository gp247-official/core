<?php

namespace GP247\Core\Tests\Feature\Rbac;

use GP247\Core\AdminShell\Application\AuthorizeAdminAction;
use GP247\Core\AdminShell\Application\PermissionResolver;
use GP247\Core\AdminShell\Domain\AdminActionAuthorizer;
use GP247\Core\Tests\TestCase;
use GP247\Core\Tests\Unit\AdminShell\Support\FakeAdminUser;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Log;

/**
 * A fence that fails always denies the action — also when the error cannot be reported
 * (log directory not writable) or when no application container is available. The error is
 * still written to the log when it can be.
 *
 * Runs as a Feature test on purpose: the application helpers (gp247_report) are loaded, which
 * is the situation where reporting used to escape the authorization decision.
 *
 * @aidlc-unit rbac
 * @aidlc-story US-RBAC-action-fence-fail-closed
 * @aidlc-adr admin-shell_action-fence-seam
 */
class ActionFenceFailClosedTest extends TestCase
{
    /** @var string Temporary directory of the test's daily log. */
    private string $logDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zzfence-' . uniqid();
        mkdir($this->logDir);
    }

    protected function tearDown(): void
    {
        Log::forgetChannel('daily');
        foreach (glob($this->logDir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->logDir);
        parent::tearDown();
    }

    /**
     * Authorize a screen action through a fence that throws.
     *
     * @return \GP247\Core\AdminShell\Domain\AuthorizationDecision
     */
    private function authorizeThroughFailingFence()
    {
        $useCase = new AuthorizeAdminAction(new PermissionResolver(), new AdminActionAuthorizer(), null, static function () {
            throw new \RuntimeException('zz fence classifier exploded');
        });

        return $useCase->authorize(new FakeAdminUser(administrator: true), 'gp247_admin/product', 'mount');
    }

    /**
     * Point the daily log at $path (forgetting the channel already built).
     *
     * @param string $path
     * @return void
     */
    private function dailyLogAt(string $path): void
    {
        config(['logging.channels.daily.path' => $path]);
        Log::forgetChannel('daily');
    }

    public function test_a_failing_fence_denies_the_action_even_when_the_error_cannot_be_written_to_the_log(): void
    {
        // WHY a regular file as the parent: the log handler cannot create a directory under a file.
        $blocker = $this->logDir . DIRECTORY_SEPARATOR . 'not-a-dir';
        file_put_contents($blocker, '');
        $this->dailyLogAt($blocker . DIRECTORY_SEPARATOR . 'sub' . DIRECTORY_SEPARATOR . 'gp247.log');

        $decision = $this->authorizeThroughFailingFence();

        $this->assertFalse($decision->isAllowed());
        $this->assertSame('action_fence_error', $decision->reason());
    }

    public function test_a_failing_fence_denies_the_action_when_no_application_container_is_available(): void
    {
        $app = Container::getInstance();
        Container::setInstance(new Container());
        try {
            $decision = $this->authorizeThroughFailingFence();
        } finally {
            Container::setInstance($app);
        }

        $this->assertFalse($decision->isAllowed());
        $this->assertSame('action_fence_error', $decision->reason());
    }

    public function test_a_failing_fence_is_still_written_to_the_daily_log(): void
    {
        $this->dailyLogAt($this->logDir . DIRECTORY_SEPARATOR . 'gp247.log');

        $decision = $this->authorizeThroughFailingFence();

        $this->assertSame('action_fence_error', $decision->reason());
        $written = implode('', array_map('file_get_contents', glob($this->logDir . DIRECTORY_SEPARATOR . 'gp247*.log') ?: []));
        $this->assertStringContainsString('zz fence classifier exploded', $written);
    }
}
