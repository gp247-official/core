<?php

namespace GP247\Core\Tests\Feature\AdminShell;

use GP247\Core\Support\ListSearch\ListSearchLanguage;
use GP247\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;

/**
 * A list can show its page before the total is known: the pending pagination partial shows the range of the page,
 * "counting…" in place of the total, the previous / next buttons, and asks the screen to count once rendered.
 *
 * @aidlc-unit admin-shell
 * @aidlc-story US-UI-002
 */
class PaginationPendingTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        // The language seeder adds new labels with insertOrIgnore on install and gp247:update; do the same here.
        DB::connection(GP247_DB_CONNECTION)->table(GP247_DB_PREFIX . 'languages')->insertOrIgnore(ListSearchLanguage::rows());
        // Texts are memoised per process; an earlier test may have read them before the row above existed.
        (new \ReflectionProperty(\GP247\Core\Models\Languages::class, 'getList'))->setValue(null, []);
    }

    /**
     * @param string $html
     * @param string $action
     * @return bool Whether the button calling $action carries the disabled attribute.
     */
    private function disabled(string $html, string $action): bool
    {
        preg_match('/<button[^>]*wire:click="' . $action . '"[^>]*>/s', $html, $m);
        $tag = preg_replace('/\s(class|wire:loading\.attr)="[^"]*"/', '', $m[0] ?? '');

        return preg_match('/\sdisabled(\s|>|=)/', $tag) === 1;
    }

    /**
     * @param int $page
     * @param int $rows Rows fetched for the page (one more than the page size means a next page exists).
     * @return string
     */
    private function render(int $page, int $rows): string
    {
        $paginator = new Paginator(range(1, $rows), 2, $page);

        return (string) $paginator->links('gp247-admin::partials.pagination-pending', ['countAction' => 'countSearchTotal']);
    }

    public function test_the_page_range_shows_with_counting_in_place_of_the_total(): void
    {
        app()->setLocale('en');
        $html = $this->render(2, 3);

        $this->assertStringContainsString('3–4', $html);
        $this->assertStringContainsString('data-testid="admin-pagination-counting"', $html);
        $this->assertStringContainsString(gp247_language_render('admin.pagination.counting'), $html);
        $this->assertStringNotContainsString('admin.pagination.counting', $html, 'the label has a text');
    }

    public function test_it_asks_the_screen_to_count_once_rendered(): void
    {
        $this->assertStringContainsString('wire:init="countSearchTotal"', $this->render(1, 3));
    }

    public function test_previous_and_next_follow_the_rows_fetched(): void
    {
        $first = $this->render(1, 3);
        $this->assertTrue($this->disabled($first, 'previousPage'), 'no previous page on the first page');
        $this->assertFalse($this->disabled($first, 'nextPage'), 'a third row fetched: a next page exists');

        $last = $this->render(3, 2);
        $this->assertFalse($this->disabled($last, 'previousPage'));
        $this->assertTrue($this->disabled($last, 'nextPage'), 'no row beyond the page: last page');
    }
}
