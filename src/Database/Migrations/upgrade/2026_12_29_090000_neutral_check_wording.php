<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Wording of the system checks: the summary spoke of "security" and the form note of "this plugin",
 * while both also cover other things. Only a row still holding the exact old default text is
 * changed — a label the site owner edited is kept.
 *
 * Idempotent: a second run finds no old text left. down() restores the old text only where the
 * row still holds the text written here.
 *
 * @aidlc-unit admin-shell
 * @aidlc-story US-admin-shell-system-alerts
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
            'admin.alerts.summary_critical' => [
                'en' => ['Critical security issues: :count', 'Critical issues: :count'],
                'vi' => ['Lỗi bảo mật nghiêm trọng: :count', 'Vấn đề nghiêm trọng: :count'],
                'ja' => ['重大なセキュリティ問題: :count 件', '重大な問題: :count 件'],
            ],
            'admin.alerts.summary_ok' => [
                'en' => ['All :count security checks passed', 'All :count checks passed'],
                'ja' => [':count 件のセキュリティ確認にすべて合格しました', ':count 件すべての確認に合格しました'],
            ],
            'admin.config_form.readiness_all_ok' => [
                'en' => ['Everything this plugin needs is in place.', 'Everything needed is in place.'],
                'vi' => ['Đã đủ điều kiện để plugin hoạt động.', 'Đã đủ điều kiện để hoạt động.'],
                'ja' => ['このプラグインに必要な条件はすべて揃っています。', '必要な条件はすべて揃っています。'],
            ],
            'admin.config_form.readiness_failed' => [
                'en' => ['Could not check the conditions this plugin needs. See the system log.', 'Could not check whether everything needed is in place. See the system log.'],
                'vi' => ['Không kiểm tra được điều kiện của plugin. Xem nhật ký hệ thống.', 'Không kiểm tra được điều kiện hoạt động. Xem nhật ký hệ thống.'],
                'ja' => ['このプラグインに必要な条件を確認できませんでした。システムログを確認してください。', '必要な条件を確認できませんでした。システムログを確認してください。'],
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
