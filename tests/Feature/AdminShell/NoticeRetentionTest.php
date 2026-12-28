<?php

namespace GP247\Core\Tests\Feature\AdminShell;

use Carbon\CarbonImmutable;
use GP247\Core\Models\AdminNotice;
use GP247\Core\PersonalData\Application\PersonalDataRegistry;
use GP247\Core\PersonalData\Application\Retention\RetentionSweeper;
use GP247\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;

/**
 * Old notices are cleaned like the other data the site keeps for a while: read ones after 90
 * days, unread ones after a year, both changeable on the "Data retention" screen.
 *
 * @aidlc-unit admin-shell
 * @aidlc-story US-admin-shell-notice-retention
 */
class NoticeRetentionTest extends TestCase
{
    use DatabaseTransactions;

    public function test_old_notices_go_and_recent_or_unread_ones_stay(): void
    {
        $now = CarbonImmutable::now();
        foreach ([['read-old', 1, 91], ['read-new', 1, 89], ['unread-old', 0, 366], ['unread-new', 0, 364]] as [$id, $status, $days]) {
            $notice = AdminNotice::create(['type' => 'zz', 'type_id' => $id, 'admin_id' => 'zz', 'admin_created' => '0', 'content' => 'x', 'status' => $status]);
            AdminNotice::whereKey($notice->id)->toBase()->update(['created_at' => $now->subDays($days), 'updated_at' => $now]);
        }

        foreach (['core.notices_read', 'core.notices_unread'] as $key) {
            app(RetentionSweeper::class)->slice(PersonalDataRegistry::retentionItem($key), $now);
        }

        $this->assertSame(['read-new', 'unread-new'], AdminNotice::where('type', 'zz')->orderBy('type_id')->pluck('type_id')->all());
    }

    public function test_both_have_a_name_in_every_default_language(): void
    {
        foreach (['read', 'unread'] as $state) {
            $texts = \GP247\Core\PersonalData\Infrastructure\PersonalDataLanguage::texts()['admin.personal_data.retention.item.notices_' . $state];
            $this->assertCount(3, array_filter($texts));
        }
    }
}
