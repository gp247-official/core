<?php

namespace GP247\Core\AdminShell\Http\Livewire;

use GP247\Core\AdminShell\Domain\AdminUserContract;
use GP247\Core\AdminShell\Infrastructure\StoreConfigForm;
use GP247\Core\Mail\SmtpHostGuard;
use GP247\Core\Models\AdminConfig;
use GP247\Core\Support\StepUp\Concerns\ConfirmsAccessChange;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;

/**
 * Email / SMTP settings (ADR-001/005). Gated by `admin_config`.
 *
 * Mirrors the legacy two-column layout: an "Email mode" card (email_action_*
 * keys + the global `smtp_mode` toggle) and an "SMTP configuration" card that is
 * shown only while SMTP mode is on. All fields commit only on Save (ADR-005
 * amended 2026-09-05): the store-scoped smtp and email_action keys via the
 * inherited save()/$values pipeline, and the global `smtp_mode` flag via this
 * class's save() override (it lives in the 'global' group, outside keys()).
 *
 * @aidlc-unit admin-shell-rbac
 * @aidlc-story US-UI-005, US-UI-008
 * @aidlc-adr ADR-001, ADR-005
 */
class EmailSettingsForm extends StoreConfigForm
{
    use ConfirmsAccessChange;

    protected ?string $permission = 'admin_config';

    /** @var bool Whether outgoing mail uses SMTP (global config `smtp_mode`). */
    public bool $smtpMode = false;

    /**
     * Whether outgoing mail is queued (global config `email_action_queue`). A single
     * site-wide switch managed only by the site (root) admin — like `smtp_mode` — since
     * queuing depends on the server's queue worker/cron, not per-store (upgraded to the
     * 'global' group in the DB + DataDefaultSeeder). Store-admins never flip it.
     *
     * @var bool
     */
    public bool $queueMode = false;

    /**
     * Keys shown in the "Email mode" card.
     *
     * @return array<int, string>
     */
    protected function modeKeys(): array
    {
        return ['email_action_mode'];
    }

    /**
     * Keys shown in the "SMTP configuration" card.
     *
     * @return array<int, string>
     */
    protected function smtpKeys(): array
    {
        return ['smtp_host', 'smtp_user', 'smtp_password', 'smtp_security', 'smtp_port', 'smtp_name', 'smtp_from'];
    }

    /**
     * @return array<int, string>
     */
    protected function keys(): array
    {
        return array_merge($this->modeKeys(), $this->smtpKeys());
    }

    /**
     * A store without its own mail server uses the mail of the site, whatever the root store has
     * entered here: showing the root server as "inherited" described something that never happens.
     *
     * @param string $key
     * @return bool
     *
     * @aidlc-story US-CMP-mail-host-missing
     */
    public function inheritsShared(string $key): bool
    {
        return !in_array($key, $this->smtpKeys(), true);
    }

    /**
     * SMTP settings go to the mail transport, not to a page: store them exactly as entered
     * so a password or sender name with & or " reaches the mail server unchanged.
     *
     * @return array<int, string>
     *
     * @aidlc-unit admin-shell
     * @aidlc-story US-admin-shell-config-value-verbatim
     */
    protected function verbatimKeys(): array
    {
        return $this->smtpKeys();
    }

    /**
     * @return array<string, string>
     */
    protected function fieldTypes(): array
    {
        return [
            'email_action_mode' => 'toggle',
            // WHY: a fixed dropdown, not free text — the value maps token-exactly via
            // SmtpTransport::scheme() (only lowercase 'ssl'/'tls' work), so a typo like
            // "SSL" would silently downgrade to an unencrypted connection.
            'smtp_security' => 'select',
            'smtp_port' => 'number',
            // WHY: render as a masked password field, never plain text
            // (NFR-SEC-mail-secret-display, RISK-SEC-mail-password-plaintext).
            'smtp_password' => 'password',
        ];
    }

    /**
     * Select options for the smtp_security dropdown. Empty value = no encryption;
     * 'tls' = STARTTLS (port 587), 'ssl' = implicit TLS/smtps (port 465). Tokens are
     * lowercase to match SmtpTransport::scheme() exactly.
     *
     * @return array<string, array<int|string, string>>
     */
    protected function fieldOptions(): array
    {
        return [
            'smtp_security' => [
                '' => gp247_language_quickly('email.config_smtp.smtp_security_none', 'None (no encryption)'),
                'tls' => gp247_language_quickly('email.config_smtp.smtp_security_tls', 'TLS — STARTTLS (port 587)'),
                'ssl' => gp247_language_quickly('email.config_smtp.smtp_security_ssl', 'SSL — implicit TLS (port 465)'),
            ],
        ];
    }

    /**
     * @return string
     */
    protected function heading(): string
    {
        return gp247_language_render('admin.cfg_email');
    }

    /**
     * Seed the live-edit values, then load the global SMTP-mode flag.
     *
     * @return void
     */
    public function mount(): void
    {
        parent::mount();

        // WHY: read the row directly (not the cached gp247_config_global helper)
        // so the toggle reflects the persisted value immediately after a change.
        $globalStore = defined('GP247_STORE_ID_GLOBAL') ? GP247_STORE_ID_GLOBAL : 0;
        $value = AdminConfig::where('key', 'smtp_mode')
            ->where('group', 'global')
            ->where('store_id', $globalStore)
            ->value('value');

        $this->smtpMode = (bool) (int) $value;

        // email_action_queue is now a GLOBAL switch too (like smtp_mode): site-admin only.
        $queue = AdminConfig::where('key', 'email_action_queue')
            ->where('group', 'global')
            ->where('store_id', $globalStore)
            ->value('value');

        $this->queueMode = (bool) (int) $queue;
    }

    /**
     * Persist the global SMTP-mode flag as part of Save (no longer a live hook).
     *
     * WHY: smtp_mode lives in the 'global' config group, outside the store-scoped
     * keys() that the parent save() iterates, so it is written here rather than by
     * the inherited persistValue(). Called only by save() — nothing persists on
     * change, so a stray toggle never reaches the DB (ADR-005 amended 2026-09-05).
     *
     * @return void
     */
    private function persistSmtpMode(): void
    {
        // (string) cast: store_id is char(36); an int bind coerces the column to
        // DOUBLE (ADR compat-foundation_store-id-string-identity).
        $globalStore = defined('GP247_STORE_ID_GLOBAL') ? GP247_STORE_ID_GLOBAL : 0;

        AdminConfig::where('key', 'smtp_mode')
            ->where('group', 'global')
            ->where('store_id', (string) $globalStore)
            ->update(['value' => $this->smtpMode ? '1' : '0']);
    }

    /**
     * Persist the global `email_action_queue` flag on Save — same site-admin-only,
     * base-scope-only rule as smtp_mode (it lives in the 'global' group, outside the
     * store-scoped keys()). Called by save() only when NOT at a sub-store scope.
     *
     * @return void
     */
    private function persistQueueMode(): void
    {
        $globalStore = defined('GP247_STORE_ID_GLOBAL') ? GP247_STORE_ID_GLOBAL : 0;

        AdminConfig::where('key', 'email_action_queue')
            ->where('group', 'global')
            ->where('store_id', (string) $globalStore)
            ->update(['value' => $this->queueMode ? '1' : '0']);
    }

    /**
     * The root store's mail settings carry the reset mails of administrators, so only an
     * administrator changes them. The mail server of another store stays with whoever manages
     * that store: administrators' reset mails never go through it.
     *
     * @return bool
     *
     * @aidlc-story US-admin-shell-privileged-store-settings
     * @aidlc-adr admin-shell_privileged-store-settings
     */
    protected function writesRequireAdministrator(): bool
    {
        return !$this->isSubStoreScope();
    }

    /**
     * @return string
     */
    protected function stepUpView(): string
    {
        return 'gp247-admin::livewire.email-settings';
    }

    /**
     * Whether the current user may save this form (hides the button; save() enforces it).
     *
     * @return bool
     */
    private function mayWrite(): bool
    {
        return !$this->writesRequireAdministrator() || app(AdminUserContract::class)->isAdministrator();
    }

    /**
     * A blank password field means "keep the saved one" — but not towards another server, or
     * without encryption: whoever runs it would receive the saved password at the next mail.
     *
     * @return void
     * @throws ValidationException When the password must be typed again.
     */
    private function requirePasswordForNewServer(): void
    {
        if ((string) ($this->values['smtp_password'] ?? '') !== '' || trim((string) ($this->values['smtp_user'] ?? '')) === '') {
            return;
        }
        $saved = AdminConfig::where('store_id', (string) $this->scopeStoreId())
            ->whereIn('key', ['smtp_host', 'smtp_security', 'smtp_password'])->get()->keyBy('key');
        if ((string) $saved->get('smtp_password')?->getRawOriginal('value') === '') {
            return;
        }
        $host = trim((string) ($this->values['smtp_host'] ?? ''));
        $moved = $host !== '' && strcasecmp($host, trim((string) $saved->get('smtp_host')?->value)) !== 0;
        $exposed = (string) ($this->values['smtp_security'] ?? '') === '' && (string) $saved->get('smtp_security')?->value !== '';
        if (!$moved && !$exposed) {
            return;
        }

        $message = gp247_language_quickly('admin.smtp_password_again', 'Enter the SMTP password again to change the mail server or turn encryption off.');
        $this->notify('error', $message);

        throw ValidationException::withMessages(['values.smtp_password' => $message]);
    }

    /**
     * A store other than the root one cannot use a mail server inside this server's network.
     *
     * @return void
     * @throws ValidationException
     *
     * @aidlc-story US-CMP-store-smtp-public-host
     */
    private function refuseInternalServer(): void
    {
        if (!$this->isSubStoreScope() || !SmtpHostGuard::internal((string) ($this->values['smtp_host'] ?? ''), true)) {
            return;
        }
        $message = gp247_language_quickly('admin.smtp_host_internal', 'A store cannot use a mail server inside the internal network. Enter the address of a public mail server, or leave it empty to use the site mail.');
        $this->notify('error', $message);

        throw ValidationException::withMessages(['values.smtp_host' => $message]);
    }

    /**
     * Persist the whole form on explicit Save: the global smtp_mode flag plus the
     * store-scoped email_action_* / smtp_* keys handled by the parent. No field
     * persists on change — the Save button is the single commit point, matching the
     * generic config screen (ADR-005 amended 2026-09-05).
     *
     * @return void
     * @throws \GP247\Core\AdminShell\Domain\AuthorizationException When denied.
     */
    public function save(): void
    {
        // Authorize before the first write so an unauthorized Save persists nothing.
        $this->authorizeAction('update');
        $this->refuseInternalServer();
        $this->requirePasswordForNewServer();
        // Password reset links travel through this server: ask who is saving, before any write.
        if (!$this->requireStepUp('save')) {
            return;
        }

        // smtp_mode is a single GLOBAL switch ("does this site use SMTP at all?")
        // managed only at the base (root) scope. A sub-store Save never touches it, so
        // a store-admin can never flip the system-wide switch — only their own SMTP
        // params (US-AUI-core-config-store-scope, decision 5.1). Enforced server-side,
        // not just by hiding the toggle in the view.
        if (!$this->isSubStoreScope()) {
            $this->persistSmtpMode();
            $this->persistQueueMode();
        }

        // Parent persists keys() (email_action_* + smtp_*) and emits the single
        // "setting saved" toast for the whole form.
        parent::save();
    }

    /**
     * Build the environment-aware delivery guidance shown above the settings.
     *
     * Read-only (never probes the OS): derives a recommended state from the queue
     * toggle, QUEUE_CONNECTION and the auto-scheduler flag so the site owner sees
     * exactly which setup applies and — when relevant — the cron line to copy.
     *
     * States:
     *  - direct        : queue off → mail sent in-request, no cron needed.
     *  - queue_sync    : queue on but QUEUE_CONNECTION=sync → still synchronous.
     *  - queue_auto    : queue on, real connection, GP247 auto-schedules the drain
     *                    → one standard `schedule:run` cron is enough.
     *  - queue_manual  : queue on, real connection, auto-scheduler disabled
     *                    → a persistent worker (supervisor) must drain the queue.
     *
     * @return array{state:string, connection:string, cron:string}
     *
     * @aidlc-unit admin-shell-rbac
     * @aidlc-story US-AUI-smtp-secret-queue-guard
     * @aidlc-adr compat-foundation_mail-delivery-hardening
     */
    protected function mailGuide(): array
    {
        $connection = (string) config('queue.default');
        $queueOn = $this->queueMode;
        $autoScheduler = (bool) config('gp247-config.mail.schedule_queue_worker', true);

        $state = \GP247\Core\Mail\MailQueueAdvisor::guideState($queueOn, $connection, $autoScheduler);

        return [
            'state' => $state,
            'connection' => $connection,
            'cron' => '* * * * * cd ' . base_path() . ' && php artisan schedule:run >> /dev/null 2>&1',
        ];
    }

    /**
     * Render the two-card email/SMTP layout (overrides the generic config table).
     *
     * @return View
     */
    public function render(): View
    {
        $configs = $this->configs()->keyBy('key');
        $types = $configs->mapWithKeys(fn ($c) => [$c->key => $this->typeOf($c->key)])->all();
        $options = $configs->mapWithKeys(fn ($c) => [$c->key => $this->optionsOf($c->key)])->all();

        return view('gp247-admin::livewire.email-settings', [
            'configs' => $configs,
            'types' => $types,
            'options' => $options,
            'modeKeys' => $this->modeKeys(),
            'smtpKeys' => $this->smtpKeys(),
            'mailGuide' => $this->mailGuide(),
            'mayWrite' => $this->mayWrite(),
            // Per-store scope UI (US-AUI-core-config-store-scope): the two-card view
            // renders its own picker/badges since it does not use the generic table.
            // Chrome shows only for the ROOT admin (US-admin-shell-store-scope-ui-root-only).
            'storeScope' => $this->storeScopeUiVisible(),
            'subStoreScope' => $this->isSubStoreScope() && $this->isRootScope(),
            // The global "Use SMTP" switch is shown only at the ROOT base scope: hidden
            // at any sub-store (a store-admin, or the root admin viewing a picked store),
            // so only the site owner flips the system-wide switch (decision 5.1).
            'showGlobalSmtpToggle' => !$this->isSubStoreScope(),
            // email_action_queue is a global site-admin-only switch too — same gate.
            'showGlobalQueueToggle' => !$this->isSubStoreScope(),
        ])->layout('gp247-admin::layouts.admin', ['title' => $this->heading()]);
    }
}
