<?php

namespace GP247\Core\Backup\Application;

use GP247\Core\Backup\Domain\Archive;
use GP247\Core\Backup\Domain\BackupKeyError;
use GP247\Core\Backup\Domain\BackupNotSetUp;
use GP247\Core\Backup\Domain\BackupRefused;
use GP247\Core\Backup\Infrastructure\Format\ArchiveReader;
use GP247\Core\Backup\Infrastructure\Store\JobRepository;
use GP247\Core\Models\AdminConfig;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Reset of the site backup keys, for a site that lost both the backup password and the recovery
 * key, or whose keys can no longer be trusted. The site goes back to the first set-up. It opens
 * and deletes no archive: each one still carries its private key wrapped with the secrets it was
 * made under.
 *
 * One path for the settings screen and the command line. Rights and the sign-in confirmation are
 * the caller's; the result (refusals too) is logged here and the site owner is mailed.
 *
 * @aidlc-unit backup-engine
 * @aidlc-story US-backup-engine-key-reset
 * @aidlc-adr backup-engine_envelope-encryption, backup-engine_tamper-evidence
 */
final class KeyResetService
{
    public const ACTION = 'key_reset';

    private KeyService $keys;
    private JobRepository $jobs;

    /**
     * @param KeyService|null    $keys
     * @param JobRepository|null $jobs
     */
    public function __construct(?KeyService $keys = null, ?JobRepository $jobs = null)
    {
        $this->keys = $keys ?? app(KeyService::class);
        $this->jobs = $jobs ?? new JobRepository;
    }

    /**
     * @param string $code Confirmation: KeyService::resetCode() typed back.
     * @param string $by   Who asked, for the mail (admin username or "command line").
     * @return array{signing_key_kept: bool, archives: int} archives: finished backups left as they are.
     * @throws BackupNotSetUp  When there are no keys to reset.
     * @throws BackupKeyError  CODE_MISMATCH.
     * @throws BackupRefused   ALREADY_RUNNING while a backup, restore or import is active.
     */
    public function reset(string $code, string $by): array
    {
        try {
            $kept = DB::connection(GP247_DB_CONNECTION)->transaction(function () use ($code) {
                // The row every backup, restore and import locks before it queues its job: none can be
                // queued between this check and the removal.
                AdminConfig::where('store_id', GP247_STORE_ID_GLOBAL)->where('key', BackupFeature::CONFIG_KEY)->lockForUpdate()->first();
                if ($this->jobs->hasActiveWriteJob()) {
                    throw new BackupRefused(BackupRefused::ALREADY_RUNNING);
                }
                $kept = $this->keys->reset($code);
                if (!$kept) {
                    self::markArchivesUnverified();
                }

                return $kept;
            });
        } catch (BackupNotSetUp|BackupKeyError|BackupRefused $e) {
            BackupAudit::record(self::ACTION, BackupAudit::REFUSED, ['reason' => $e instanceof BackupNotSetUp ? 'not_set_up' : $e->reason]);

            throw $e;
        }
        BackupAudit::record(self::ACTION, BackupAudit::OK, ['status' => $kept ? 'signing_key_kept' : 'signing_key_dropped']);
        app(BackupNotifier::class)->keysReset($by);

        return ['signing_key_kept' => $kept, 'archives' => self::finishedArchives()];
    }

    /**
     * The signing key archives were made with is gone: their origin can no longer be proved.
     * WHY: under the next signing key they would be refused as altered files although nobody
     * touched them; "unverified" keeps them restorable with their own password.
     *
     * @return void
     */
    public static function markArchivesUnverified(): void
    {
        self::archives()->where('origin', ArchiveReader::ORIGIN_SITE)->update(['origin' => ArchiveReader::ORIGIN_UNVERIFIED]);
    }

    /**
     * @return int Finished backups in the catalogue (the ones a reset leaves needing their old secret); 0 when it cannot be read.
     */
    public static function finishedArchives(): int
    {
        try {
            return self::archives()->whereIn('status', [Archive::STATUS_OK, Archive::STATUS_BROKEN])->count();
        } catch (QueryException $e) {
            // A damaged site may have lost the catalogue table; the number is only information.
            return 0;
        }
    }

    /**
     * @return \Illuminate\Database\Query\Builder
     */
    private static function archives()
    {
        return DB::connection(GP247_DB_CONNECTION)->table(GP247_DB_PREFIX . 'backup_archive');
    }
}
