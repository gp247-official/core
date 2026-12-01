<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The cache screen became "Performance & cache": its title and menu entry get the new name, and
 * the English "Cache categoty" is spelled right. Only rows still holding the exact old default
 * text are changed — a label the site owner edited is kept. New labels of the screen come from
 * DataLanguageSeeder / Locales/ja.php (gp247:core-update), not from here.
 *
 * Idempotent: a second run finds no old text left. down() restores the old text only where the
 * row still holds the text written here.
 *
 * @aidlc-unit admin-shell
 * @aidlc-story US-AUI-cache-config-hardening, US-AUI-performance-cache-screen
 * @aidlc-adr admin-shell_performance-cache-screen
 */
return new class extends Migration
{
    /**
     * Code => location => [old default text, new default text].
     *
     * @return array<string, array<string, array{0: string, 1: string}>>
     */
    public function renames(): array
    {
        return [
            'admin.cache.title' => [
                'vi' => ['Cấu hình bộ nhớ Cache', 'Hiệu năng & Cache'],
                'en' => ['config cache manager', 'Performance & cache'],
                'ja' => ['キャッシュ設定', 'パフォーマンスとキャッシュ'],
            ],
            'admin.cache.cache_category' => [
                'en' => ['Cache categoty', 'Cache category'],
            ],
            'admin.menu_titles.cache_manager' => [
                'vi' => ['Bộ nhớ đệm', 'Hiệu năng & Cache'],
                'en' => ['Cache', 'Performance & cache'],
                'ja' => ['キャッシュ', 'パフォーマンスとキャッシュ'],
            ],
        ];
    }

    /**
     * Replace the untouched old texts with the new ones.
     *
     * @return void
     */
    public function up(): void
    {
        $this->swap(0, 1);
    }

    /**
     * Put the old texts back where the new ones are untouched.
     *
     * @return void
     */
    public function down(): void
    {
        $this->swap(1, 0);
    }

    /**
     * @param int $from Index of the text to look for.
     * @param int $to   Index of the text to write.
     * @return void
     */
    private function swap(int $from, int $to): void
    {
        $table = GP247_DB_PREFIX . 'languages';
        if (!Schema::connection(GP247_DB_CONNECTION)->hasTable($table)) {
            return;
        }
        foreach ($this->renames() as $code => $locations) {
            foreach ($locations as $location => $texts) {
                $query = DB::connection(GP247_DB_CONNECTION)->table($table)->where('code', $code)->where('location', $location);
                // WHY compare in PHP: the column collation is case-insensitive, so a label the
                // owner changed only in letter case would match the old default in SQL.
                if ((clone $query)->value('text') === $texts[$from]) {
                    $query->update(['text' => $texts[$to]]);
                }
            }
        }
    }
};
