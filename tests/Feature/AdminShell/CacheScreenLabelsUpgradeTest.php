<?php

namespace GP247\Core\Tests\Feature\AdminShell;

use GP247\Core\Database\Seeders\DataLanguageSeeder;
use GP247\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;

/**
 * Running sites get the new names of the cache screen and the corrected English labels, but a
 * label the site owner already changed is kept; a fresh install ships the same texts.
 *
 * @aidlc-unit admin-shell
 * @aidlc-story US-AUI-cache-config-hardening, US-AUI-performance-cache-screen
 * @aidlc-adr admin-shell_performance-cache-screen
 */
class CacheScreenLabelsUpgradeTest extends TestCase
{
    use DatabaseTransactions;

    private const MIGRATION = '/src/Database/Migrations/upgrade/2026_12_02_053754_rename_cache_screen_labels.php';

    /**
     * @return object The upgrade migration.
     */
    private function migration(): object
    {
        return require dirname(__DIR__, 3) . self::MIGRATION;
    }

    /**
     * @param string $code
     * @param string $location
     * @param string $text
     * @return void
     */
    private function setLabel(string $code, string $location, string $text): void
    {
        $table = DB::connection(GP247_DB_CONNECTION)->table(GP247_DB_PREFIX . 'languages');
        $table->where('code', $code)->where('location', $location)->delete();
        $table->insert(['code' => $code, 'location' => $location, 'text' => $text, 'position' => explode('.', $code)[0] . '.' . explode('.', $code)[1]]);
    }

    /**
     * @param string $code
     * @param string $location
     * @return string|null
     */
    private function label(string $code, string $location): ?string
    {
        return DB::connection(GP247_DB_CONNECTION)->table(GP247_DB_PREFIX . 'languages')
            ->where('code', $code)->where('location', $location)->value('text');
    }

    public function test_the_old_default_labels_are_replaced_and_a_second_run_changes_nothing(): void
    {
        $migration = $this->migration();
        foreach ($migration->renames() as $code => $texts) {
            foreach ($texts as $location => [$old]) {
                $this->setLabel($code, $location, $old);
            }
        }

        $migration->up();
        $migration->up();

        foreach ($migration->renames() as $code => $texts) {
            foreach ($texts as $location => [, $new]) {
                $this->assertSame($new, $this->label($code, $location), $code . ' / ' . $location);
            }
        }
        $this->assertSame('Cache category', $this->label('admin.cache.cache_category', 'en'));
    }

    public function test_a_label_the_site_owner_changed_is_kept(): void
    {
        $this->setLabel('admin.menu_titles.cache_manager', 'en', 'Speed');

        $this->migration()->up();

        $this->assertSame('Speed', $this->label('admin.menu_titles.cache_manager', 'en'));
    }

    public function test_a_label_changed_only_in_letter_case_is_kept(): void
    {
        $this->setLabel('admin.cache.cache_category', 'en', 'CACHE CATEGOTY');

        $this->migration()->up();

        $this->assertSame('CACHE CATEGOTY', $this->label('admin.cache.cache_category', 'en'));
    }

    public function test_rolling_back_restores_only_the_labels_it_changed(): void
    {
        $migration = $this->migration();
        $this->setLabel('admin.cache.cache_category', 'en', 'Cache categoty');
        $this->setLabel('admin.cache.title', 'en', 'My cache screen');

        $migration->up();
        $migration->down();

        $this->assertSame('Cache categoty', $this->label('admin.cache.cache_category', 'en'));
        $this->assertSame('My cache screen', $this->label('admin.cache.title', 'en'));
    }

    public function test_a_fresh_install_ships_the_same_new_labels(): void
    {
        $seeded = [];
        foreach ((new DataLanguageSeeder())->dataLang() as $row) {
            $seeded[$row['code'] . '|' . $row['location']] = $row['text'];
        }

        foreach ($this->migration()->renames() as $code => $texts) {
            foreach ($texts as $location => [, $new]) {
                $this->assertSame($new, $seeded[$code . '|' . $location] ?? null, $code . ' / ' . $location);
            }
        }
    }
}
