<?php

namespace GP247\Core\Backup\Console;

use GP247\Core\Backup\Application\BackupAudit;
use GP247\Core\Backup\Application\KeyResetService;
use GP247\Core\Backup\Application\KeyService;
use GP247\Core\Backup\Console\Concerns\BackupCommandSupport;
use GP247\Core\Backup\Domain\BackupKeyError;
use GP247\Core\Backup\Domain\BackupNotSetUp;
use GP247\Core\Backup\Domain\BackupRefused;
use GP247\Core\Console\GP247Command;

/**
 * Reset the backup keys when both the backup password and the recovery key are lost. A person
 * types the code of the keys in use; a script passes it as --confirm=<code>. The new password is
 * set on the backup screen: this command never asks for one and never prints a recovery key.
 *
 * @aidlc-unit backup-admin
 * @aidlc-story US-backup-admin-cli, US-backup-engine-key-reset
 */
class BackupKeyReset extends GP247Command
{
    use BackupCommandSupport;

    /** @var string */
    protected $signature = 'gp247:backup-key-reset
        {--confirm= : Code of the backup keys in use (required without interaction)}
        {--json}';

    /** @var string */
    protected $description = 'Reset the backup keys when both the backup password and the recovery key are lost';

    /**
     * @return int
     */
    protected function handleGp247(): int
    {
        $code = app(KeyService::class)->resetCode();
        if ($code === null) {
            return $this->notSetUp();
        }
        $this->ensureBackupTables();
        if ($this->interactive()) {
            $this->warn('If you still have the backup password or the recovery key, change the password in Admin > Backup > Settings instead: every backup keeps opening.');
            $this->line('No backup is deleted, but the ' . KeyResetService::finishedArchives() . ' backup(s) in the list will open only with the password or recovery key they were made under.');
            $this->line('No backup is made until a new backup password is set.');
            $typed = (string) $this->ask('Reset the backup keys — type ' . $code . ' to confirm');
        } else {
            $typed = (string) $this->option('confirm');
            if ($typed === '') {
                BackupAudit::record(KeyResetService::ACTION, BackupAudit::REFUSED, ['reason' => 'not_confirmed']);

                return $this->respondFailure('confirmation_required', 'Not reset: confirm with the code of the backup keys in use (--confirm=' . $code . ').');
            }
        }

        try {
            $result = (new KeyResetService)->reset($typed, 'command line');
        } catch (BackupKeyError $e) {
            return $this->respondFailure($e->reason, 'Not reset: the code does not match the backup keys in use (' . $code . ').');
        } catch (BackupRefused $e) {
            return $this->refusal($e);
        } catch (BackupNotSetUp) {
            // Reset on the screen while this command was waiting for the answer.
            return $this->notSetUp();
        }
        $url = gp247_route_admin('admin.backup.archives');
        if (!$this->isJson()) {
            $this->info('The backup keys are reset. Set a new backup password now: ' . $url);
            if (!$result['signing_key_kept']) {
                $this->line('The signing key could not be trusted and was replaced: older backups are now listed as "origin unverified".');
            }
        }

        return $this->respondSuccess([
            'reset' => true,
            'signing_key_kept' => $result['signing_key_kept'],
            'archives_kept' => $result['archives'],
            'set_up_url' => $url,
        ]);
    }

    /**
     * @return int
     */
    private function notSetUp(): int
    {
        return $this->respondFailure('not_set_up', 'There are no backup keys to reset: no backup password has been set.');
    }
}
