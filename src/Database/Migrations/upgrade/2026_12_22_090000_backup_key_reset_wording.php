<?php

use GP247\Core\Backup\Infrastructure\Install\BackupLanguage;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Running sites: the warning about backup keys that cannot be trusted now points to the reset in the
 * backup settings instead of "ask your developer". No schema change; the new labels of the reset
 * come from the language seeder (gp247:update), not from here.
 *
 * A text is replaced only while it is still the previous default (a text the site edited is kept).
 * Idempotent. down() leaves the texts.
 *
 * @aidlc-unit backup-admin
 * @aidlc-story US-backup-engine-key-reset
 */
return new class extends Migration
{
    /** @var array<string, array<string, string>> Previous wording: code => location => text. */
    private const PREVIOUS = [
        'admin.backup.refused.key_ring_untrusted' => [
            'en' => 'The backup keys cannot be trusted (stored unencrypted). Ask your developer to reset them; older backups can still be restored with the backup password.',
            'vi' => 'Khoá sao lưu không đáng tin (lưu không mã hoá). Hãy nhờ lập trình viên đặt lại khoá; các bản cũ vẫn phục hồi được bằng mật khẩu sao lưu.',
            'ja' => 'バックアップキーを信頼できません（暗号化されずに保存）。開発者にリセットを依頼してください。以前のバックアップはパスワードで引き続き復元できます。',
        ],
        'admin.backup.warning.key_ring_untrusted' => [
            'en' => 'The backup signing key is stored unencrypted: someone with database access may have replaced the backup keys. No backup is made until your developer resets the backup keys.',
            'vi' => 'Khoá ký sao lưu đang lưu không mã hoá: có thể ai đó có quyền vào DB đã thay khoá sao lưu. Không bản nào được tạo cho tới khi lập trình viên đặt lại khoá sao lưu.',
            'ja' => 'バックアップの署名キーが暗号化されずに保存されています。データベースにアクセスできる誰かがキーを置き換えた可能性があります。開発者がキーをリセットするまでバックアップは作成されません。',
        ],
    ];

    /**
     * @return void
     */
    public function up()
    {
        $table = GP247_DB_PREFIX . 'languages';
        if (!Schema::connection(GP247_DB_CONNECTION)->hasTable($table)) {
            return;
        }
        $texts = BackupLanguage::texts();
        foreach (self::PREVIOUS as $code => $byLocation) {
            foreach ($byLocation as $location => $previous) {
                $query = DB::connection(GP247_DB_CONNECTION)->table($table)->where('code', $code)->where('location', $location);
                // WHY compare in PHP: the column collation ignores letter case, so a text the owner
                // changed only in case would match in SQL.
                if ((clone $query)->value('text') === $previous) {
                    $query->update(['text' => $texts[$code][$location]]);
                }
            }
        }
    }

    /**
     * @return void
     */
    public function down()
    {
        // Intentionally empty: the previous texts named a way that is no longer needed.
    }
};
