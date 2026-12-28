<?php

namespace GP247\Core\Support\StepUp\Concerns;

use GP247\Core\Support\StepUp\AccessStepUp;
use GP247\Core\Support\StepUp\StepUpGate;

/**
 * ConfirmsStepUp for the forms whose Save changes who gets into the admin area. The form keeps
 * what was typed while the box is open; Save runs again once the password is confirmed.
 *
 * @aidlc-unit rbac
 * @aidlc-story US-RBAC-confirm-password-before-access-change
 * @aidlc-adr personal-data-registry_shared-step-up
 */
trait ConfirmsAccessChange
{
    use ConfirmsStepUp {
        requireStepUp as private askStepUp;
    }

    /** View holding this form, looked at when the box must open. */
    abstract protected function stepUpView(): string;

    /**
     * @param string                     $action
     * @param list<string|int|bool|null> $args
     * @return bool True when the user confirmed recently.
     */
    protected function requireStepUp(string $action, array $args = []): bool
    {
        if ($this->askStepUp($action, $args)) {
            return true;
        }
        if (!$this->stepUpBoxIsInView()) {
            // WHY: a site with its own older copy of the view would see Save do nothing at all.
            $this->stepUpOpen = false;
            $this->notify('error', gp247_language_quickly('admin.step_up.view_outdated', 'Nothing was saved: this screen uses an old copy of the admin views without the password question. Run: php artisan gp247:update --publish=core-view'));
        }

        return false;
    }

    /**
     * @return bool False when a published copy of the view does not have the box yet.
     */
    private function stepUpBoxIsInView(): bool
    {
        try {
            return str_contains((string) file_get_contents(view()->getFinder()->find($this->stepUpView())), 'access-step-up');
        } catch (\Throwable $e) {
            return true;
        }
    }

    /**
     * @return list<string>
     */
    protected function stepUpActions(): array
    {
        return ['save'];
    }

    /**
     * @return StepUpGate
     */
    protected function stepUpGate(): StepUpGate
    {
        return AccessStepUp::admin();
    }

    /**
     * @return bool For the view: whether the box asks for a second-step code.
     */
    public function stepUpAsksCode(): bool
    {
        return $this->stepUpOpen && $this->stepUpNeedsCode();
    }

    /**
     * @return int For the view: validity of the confirmation, in minutes.
     */
    public function stepUpMinutes(): int
    {
        return intdiv(AccessStepUp::SECONDS, 60);
    }
}
