<?php

namespace GP247\Core\AdminShell\Domain;

use RuntimeException;

/**
 * Raised by a screen's delete when the record is protected (a built-in role, the root
 * account, your own account). The message is a language key naming the reason, so the
 * screen can tell the user why nothing was deleted instead of reporting success.
 *
 * @aidlc-unit rbac
 * @aidlc-story US-RBAC-003, US-RBAC-management-administrator-only
 * @aidlc-adr admin-shell-rbac_rbac-management-administrator-only
 */
final class ProtectedRecordException extends RuntimeException
{
    /**
     * @param string $reasonKey Language key of the message shown to the user.
     * @param array<string, scalar> $replace Values of the placeholders of that message.
     * @return self
     */
    public static function because(string $reasonKey, array $replace = []): self
    {
        $exception = new self($reasonKey);
        $exception->replace = $replace;

        return $exception;
    }

    /** @var array<string, scalar> */
    private array $replace = [];

    /**
     * @return array<string, scalar> Values of the placeholders of the message.
     */
    public function replace(): array
    {
        return $this->replace;
    }

    /**
     * @return string Language key of the message shown to the user.
     */
    public function reasonKey(): string
    {
        return $this->getMessage();
    }
}
