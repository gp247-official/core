<?php

namespace GP247\Core\Support\StepUp;

use GP247\Core\PersonalData\Infrastructure\PersonalDataAudit;

/**
 * The "confirm it is you" gate before a change of who gets into the admin area: admin accounts,
 * the administrator role, and the mail server that carries password reset links. An open session
 * alone is then not enough to create a lasting way in. One confirmation covers these screens for
 * five minutes; it opens neither a backup nor an erasure, and theirs do not open this one.
 *
 * @aidlc-unit rbac
 * @aidlc-story US-RBAC-confirm-password-before-access-change
 * @aidlc-adr personal-data-registry_shared-step-up
 */
final class AccessStepUp
{
    public const SESSION_KEY = 'gp247_access_step_up';
    public const SECONDS = 300;
    /** Prefix of the counter of wrong answers, shared with the account settings form. */
    public const THROTTLE = 'access-step-up:';

    /**
     * @return StepUpGate
     */
    public static function admin(): StepUpGate
    {
        return new StepUpGate(new StepUpContext(
            user: fn () => function_exists('admin') ? admin()->user() : null,
            audience: 'admin',
            sessionKey: self::SESSION_KEY,
            seconds: self::SECONDS,
            throttlePrefix: self::THROTTLE,
            audit: static function (string $event, string $result, array $context): void {
                PersonalDataAudit::record($event, $result, $context, 'access', 'ACCESS');
            },
        ));
    }
}
