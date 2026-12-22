<?php

namespace GP247\Core\Backup\Infrastructure\Install;

/**
 * Texts of the reset of the backup keys (settings, backup list, e-mail), en / vi / ja. Merged by
 * BackupScreenLanguage::rows(). Each row: code => [en, vi, ja].
 *
 * @aidlc-unit backup-admin
 * @aidlc-story US-backup-engine-key-reset, US-backup-admin-dashboard, US-backup-admin-notifications
 */
final class BackupKeyResetLanguage
{
    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function rows(): array
    {
        return [
            'admin.backup.reset.title' => ['Lost both the backup password and the recovery key?', 'Mất cả mật khẩu sao lưu lẫn recovery key?', 'バックアップ用パスワードとリカバリーキーを両方なくした場合'],
            'admin.backup.reset.have_one' => ['Still have one of the two? Change the password above instead (tick "Use the recovery key instead" if you only have the key): every backup keeps opening.', 'Còn một trong hai? Hãy đổi mật khẩu ở phần trên (chỉ còn recovery key thì tick "Dùng recovery key thay mật khẩu"): mọi bản sao lưu vẫn mở được.', 'どちらか一方が残っている場合は、上のフォームでパスワードを変更してください（キーだけの場合は「代わりにリカバリーキーを使う」にチェック）。すべてのバックアップを引き続き開けます。'],
            'admin.backup.reset.effect' => ['The reset removes the backup keys so that you can set a new password. No backup is deleted, but backups made until now (:count in the list) open only with the password or recovery key they were made under.', 'Đặt lại sẽ gỡ khoá sao lưu để bạn đặt mật khẩu mới. Không bản nào bị xoá, nhưng các bản đã có (:count bản trong danh sách) chỉ mở được bằng mật khẩu hoặc recovery key lúc tạo bản.', 'リセットするとバックアップキーが削除され、新しいパスワードを設定できます。バックアップは削除されませんが、これまでのバックアップ（一覧に :count 件）は作成時のパスワードまたはリカバリーキーでしか開けません。'],
            'admin.backup.reset.gap' => ['No backup is made, scheduled ones included, until you set the new password on the next screen.', 'Site không tạo bản sao lưu nào, kể cả bản theo lịch, cho tới khi bạn đặt mật khẩu mới ở màn kế tiếp.', '次の画面で新しいパスワードを設定するまで、スケジュール分を含めバックアップは作成されません。'],
            'admin.backup.reset.code' => ['Type :code to confirm', 'Gõ :code để xác nhận', '確認のため :code を入力'],
            'admin.backup.reset.code_wrong' => ['This is not the code of the backup keys in use now. Type the code shown here.', 'Mã không khớp với khoá sao lưu đang dùng. Hãy gõ đúng mã hiện ở đây.', '現在使用中のバックアップキーのコードと一致しません。ここに表示されているコードを入力してください。'],
            'admin.backup.reset.unreadable' => ['The backup keys cannot be read or checked, so no backup is made and the password cannot be changed. The usual cause is an encryption key in the .env file that was changed or lost: put the right one back first — everything then works again. Reset only if that is not possible.', 'Không đọc hoặc không kiểm được khoá sao lưu, nên site không tạo bản nào và không đổi được mật khẩu. Nguyên nhân thường gặp là khoá mã hoá trong file .env bị đổi hoặc bị mất: hãy đặt lại đúng khoá đó trước, mọi thứ sẽ chạy lại. Chỉ đặt lại khoá sao lưu khi không làm được việc đó.', 'バックアップキーを読み取れない、または検証できないため、バックアップは作成されず、パスワードも変更できません。多くの場合、.env ファイルの暗号化キーの変更または紛失が原因です。まず正しいキーに戻してください。それで元どおり動作します。戻せない場合にのみリセットしてください。'],
            'admin.backup.reset.submit' => ['Reset the backup keys', 'Đặt lại khoá sao lưu', 'バックアップキーをリセット'],
            'admin.backup.setup.old_archives' => ['Backups made earlier are still here (:count) and are listed again after this step. They open only with the password or recovery key they were made under.', 'Các bản sao lưu tạo trước đây vẫn còn (:count bản) và hiện lại trong danh sách sau bước này. Chúng chỉ mở được bằng mật khẩu hoặc recovery key lúc tạo bản.', '以前に作成したバックアップは残っており（:count 件）、この手順の後に一覧へ再び表示されます。作成時のパスワードまたはリカバリーキーでしか開けません。'],
            'admin.backup.list.old_key' => ['Old key', 'Khoá cũ', '旧キー'],
            'admin.backup.list.old_key_help' => ['Opens only with the password or recovery key it was made under.', 'Chỉ mở được bằng mật khẩu / recovery key lúc tạo bản.', '作成時のパスワードまたはリカバリーキーでのみ開けます。'],
            'admin.backup.mail.keys_reset_title' => ['The backup keys were reset', 'Khoá sao lưu đã được đặt lại', 'バックアップキーがリセットされました'],
            'admin.backup.mail.keys_reset_body' => [':user reset the backup keys of :site at :time from :ip. No backup is made until an Administrator sets a new backup password on the backup screen. Backups made before open only with the password or recovery key they were made under. If you did not expect this, change the admin passwords now.', ':user đã đặt lại khoá sao lưu của :site lúc :time từ :ip. Site không tạo bản sao lưu nào cho tới khi Administrator đặt mật khẩu sao lưu mới ở màn sao lưu. Các bản tạo trước đó chỉ mở được bằng mật khẩu hoặc recovery key lúc tạo bản. Nếu không phải bạn mong đợi, hãy đổi mật khẩu quản trị ngay.', ':user が :time に :ip から :site のバックアップキーをリセットしました。管理者がバックアップ画面で新しいバックアップ用パスワードを設定するまで、バックアップは作成されません。以前のバックアップは作成時のパスワードまたはリカバリーキーでのみ開けます。心当たりがない場合は、すぐに管理者パスワードを変更してください。'],
        ];
    }
}
