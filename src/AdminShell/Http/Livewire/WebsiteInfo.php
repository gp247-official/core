<?php

namespace GP247\Core\AdminShell\Http\Livewire;

use GP247\Core\AdminShell\Domain\AdminUserContract;
use GP247\Core\AdminShell\Infrastructure\GP247AdminComponent;
use GP247\Core\AdminShell\Infrastructure\HasStoreScopeUi;
use GP247\Core\AdminShell\Support\AdminScreenAccess;
use GP247\Core\Models\AdminLanguage;
use GP247\Core\Models\AdminStore;
use GP247\Core\Models\AdminStoreDescription;
use GP247\Core\Support\PreChange\PreChange;
use GP247\Core\Support\PreChange\PreChangeGate;
use GP247\Core\Support\StaffHtml;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * Website information (store_info) screen (ADR-005), the modern Livewire port of
 * the legacy AdminStoreInfoController screen. Single root store: an Active toggle,
 * a left panel of store fields (logo/icon/og_image + contact details) and a right
 * panel of multilingual descriptions (title/keyword/description plus the
 * maintenance copy — maintain_content / maintain_note — folded in from the legacy
 * store_maintain screen, per active language). Field edits persist only on the
 * explicit Save action (save()); the Active toggle alone persists immediately.
 * Every write is Layer-2 authorized (ADR-001); values are gp247_clean'd. Gated by
 * the `store.full` permission.
 *
 * @aidlc-unit admin-shell-rbac
 * @aidlc-story US-UI-009
 * @aidlc-adr ADR-001, ADR-005
 */
class WebsiteInfo extends GP247AdminComponent
{
    use HasStoreScopeUi;

    protected ?string $permission = 'store.full';

    /**
     * Opt into per-store scoping (guarded at runtime by
     * gp247_store_check_multi_domain_installed(), so single-store sites are unaffected):
     * a store-admin edits their own bound store, the root admin may pick a sub-store.
     * (mod 20260905T230324, ADR admin-shell_website-info-store-scope.)
     *
     * @return bool
     */
    protected function storeScopeOptIn(): bool
    {
        return true;
    }

    // WHY: this screen's slug ('store.full') is not an admin_<resource> convention
    // name, so the base cannot derive the screen path from it — declare the real
    // route path so URI-based authorization (ADR-001 Layer-2) resolves correctly.
    protected ?string $screenUri = 'gp247_admin/store_info';

    /** @var array<string, mixed> Editable scalar store fields. */
    public array $store = [];

    /** @var bool Store active flag. */
    public bool $active = true;

    /** @var array<string, array<string, string>> Descriptions keyed by lang => field. */
    public array $desc = [];

    /**
     * Fingerprint of every field as it was loaded: save() writes only what was changed since, so a
     * tab left open does not put back values somebody else changed. Kept server-side (locked).
     *
     * @var array<string, string>
     */
    #[Locked]
    public array $loaded = [];

    /**
     * Template key awaiting confirmation. Set when Save finds a different template
     * selected; the destructive switch (removeStore/setupStore) only runs after
     * confirmTemplateSwitch(). Null when no switch is pending.
     *
     * @var string|null
     */
    public ?string $pendingTemplate = null;

    /**
     * Why a "before change" registrant (e.g. the backup snapshot) stopped the pending
     * template switch; the modal then offers "continue without a snapshot".
     * Null when nothing is blocking (US-PLG-pre-change-hook).
     *
     * @var string|null
     */
    public ?string $preChangeBlocked = null;

    /** Store scalar text fields editable on this screen (excludes domain, handled separately). */
    private const FIELDS = ['phone', 'long_phone', 'email', 'time_active', 'address', 'office', 'warehouse'];

    /** Media (image path) fields rendered with the media picker. */
    private const MEDIA = ['logo', 'icon', 'og_image'];

    /** Fields of the root store only an administrator may change. */
    private const IDENTITY = ['domain', 'email'];

    /** Select fields (language always; currency needs shop; template needs front). */
    private const SELECTS = ['language', 'currency', 'template'];

    /** Longest text each column of the store holds. */
    private const LIMITS = [
        'logo' => 255, 'icon' => 255, 'og_image' => 255, 'phone' => 20, 'long_phone' => 100, 'email' => 150,
        'time_active' => 200, 'address' => 300, 'office' => 300, 'warehouse' => 300, 'domain' => 100,
        'template' => 100, 'language' => 10, 'currency' => 10,
    ];

    /** The same for the texts of one language. */
    private const DESC_LIMITS = ['name' => 255, 'keyword' => 200, 'description' => 500, 'maintain_note' => 300];

    /**
     * Per-language description fields. `maintain_content` / `maintain_note` are
     * folded in from the legacy store_maintain screen so the maintenance copy is
     * edited on this same screen (descriptions are persisted identically).
     */
    private const DESC_FIELDS = ['name', 'keyword', 'description', 'maintain_content', 'maintain_note'];

    /**
     * Description fields holding admin-authored rich HTML (rich-text editor). These are stored
     * raw — like the legacy store_maintain / CMS content fields — because gp247_clean() (used before core 3.12)
     * htmlspecialchars-escaped its input and would break HTML rendering. Safe here:
     * the screen is RBAC-gated (store.full) and every write is Layer-2 authorized.
     */
    private const RICH_FIELDS = ['maintain_content'];

    /**
     * @return int|string The ROOT store id (default scope + single-store fallback).
     */
    private function rootStoreId()
    {
        return defined('GP247_STORE_ID_ROOT') ? GP247_STORE_ID_ROOT : 1;
    }

    /**
     * The store this screen edits — the "effective store" (mod 20260905T230324;
     * root picker dropped mod 20260905T233706): the ROOT admin always edits ROOT
     * here (per-store identity is managed at gp247_admin/MultiStore, so a picker
     * would duplicate it); a bound store-admin edits their own store (storeContext);
     * scope off / single-store → ROOT (parity). No {id} on the route ⇒ no IDOR.
     *
     * @return int|string
     */
    private function storeId()
    {
        if (!$this->storeScopeActive() || $this->isRootScope()) {
            return $this->rootStoreId();
        }

        return $this->storeContext();
    }

    /**
     * @return \GP247\Core\Models\AdminStore|null
     */
    private function storeModel()
    {
        return AdminStore::with('descriptions')->find($this->storeId());
    }

    /**
     * Load the effective store record into editable state.
     *
     * @return void
     */
    public function mount(): void
    {
        parent::mount();

        $this->loadStore();
    }

    /**
     * Load the effective store's scalar fields + multilingual descriptions into the
     * editable component state.
     *
     * @return void
     */
    private function loadStore(): void
    {
        $model = $this->storeModel();
        if ($model === null) {
            return;
        }

        foreach (array_merge(self::MEDIA, self::FIELDS, self::SELECTS, ['domain']) as $field) {
            $this->store[$field] = (string) ($model->{$field} ?? '');
        }
        $this->active = (bool) (int) $model->active;

        $descriptions = $model->descriptions->keyBy('lang');
        foreach (array_keys($this->languages()) as $code) {
            foreach (self::DESC_FIELDS as $field) {
                $this->desc[$code][$field] = (string) ($descriptions[$code][$field] ?? '');
            }
        }
        $this->loaded = $this->fingerprints();
    }

    /**
     * @return array<string, string> "store.<field>" and "desc.<lang>.<field>" => hash of the value on screen.
     *
     * @aidlc-story US-admin-shell-website-info-changed-only
     */
    private function fingerprints(): array
    {
        $marks = [];
        foreach ($this->store as $field => $value) {
            $marks['store.' . $field] = sha1((string) $value);
        }
        foreach ($this->desc as $code => $texts) {
            foreach ((array) $texts as $field => $value) {
                $marks['desc.' . $code . '.' . $field] = sha1((string) $value);
            }
        }

        return $marks;
    }

    /**
     * @param string $path  "store.<field>" or "desc.<lang>.<field>".
     * @param mixed  $value Value on screen.
     * @return bool Whether it differs from what was loaded (true when it was not loaded).
     *
     * @aidlc-story US-admin-shell-website-info-changed-only
     */
    private function changedOnScreen(string $path, $value): bool
    {
        return ($this->loaded[$path] ?? null) !== sha1((string) $value);
    }

    /**
     * Active languages keyed by code (name + icon) for the description panel.
     *
     * @return array<string, mixed>
     */
    public function languages(): array
    {
        return AdminLanguage::getListActive()->all();
    }

    /**
     * Store fields the Save action may write. Overridable so a narrower screen
     * (e.g. the MultiVendor vendor store-info) can shrink the allow-list; the
     * domain is offered only in ROOT context (platform-owner only).
     *
     * @return string[]
     *
     * @aidlc-unit admin-shell-rbac
     * @aidlc-story US-UI-009
     */
    protected function writableStoreFields(): array
    {
        $fields = array_merge(self::MEDIA, self::FIELDS, self::SELECTS);

        // WHY domain is platform-owner only: it drives multi-domain routing and the
        // store-admin domain guard. A bound store-admin (isRootScope() === false)
        // must never change it — dropped server-side even if the field were forged
        // (the blade also hides it for non-root). mod 20260905T230324,
        // RISK-SEC-website-info-domain-hijack.
        if ($this->isRootScope()) {
            $fields[] = 'domain';
            if (!$this->canEditIdentity()) {
                $fields = array_diff($fields, self::IDENTITY);
            }
        }

        return array_values($fields);
    }

    /**
     * Whether the root store's domain and email may be changed: administrators only. WHY:
     * links in mails are built on the domain and copies of every order go to the email, so
     * write access to this screen would be a way to accounts and customer data. A store
     * admin's own store is not affected.
     *
     * @return bool
     *
     * @aidlc-story US-admin-shell-privileged-store-settings
     * @aidlc-adr admin-shell_privileged-store-settings
     */
    private function canEditIdentity(): bool
    {
        return !$this->isRootScope() || app(AdminUserContract::class)->isAdministrator();
    }

    /**
     * Persist every edited store field and per-language description in one go
     * (Layer-2 gated). Field edits are deferred until this explicit Save so IME
     * users (Enter / input-mode switches mid-composition) never persist partial
     * text. All-or-nothing on validation: a taken domain aborts before any write.
     * A changed template is not written here — it opens the destructive-switch
     * confirmation (confirmTemplateSwitch) after the other fields are saved.
     *
     * @return void
     * @throws \GP247\Core\AdminShell\Domain\AuthorizationException When denied.
     *
     * @aidlc-unit admin-shell-rbac
     * @aidlc-story US-UI-009
     * @aidlc-adr ADR-001, ADR-005
     */
    public function save(): void
    {
        $this->authorizeAction('update');

        $storeId = $this->storeId();
        $this->checkStaffHtml($storeId);
        $fields = $this->writableStoreFields();

        $values = [];
        foreach ($fields as $field) {
            if (!$this->changedOnScreen('store.' . $field, $this->store[$field] ?? '')) {
                continue;
            }
            $values[$field] = gp247_text_plain((string) ($this->store[$field] ?? ''));
        }

        if (array_key_exists('domain', $values)) {
            $domain = function_exists('gp247_store_process_domain') ? gp247_store_process_domain($values['domain']) : $values['domain'];
            // WHY only when changed: an unchanged (possibly legacy-duplicated or empty)
            // domain must not block saving the other fields.
            $changed = $domain !== (string) (AdminStore::where('id', $storeId)->value('domain') ?? '');
            if ($changed && AdminStore::where('domain', $domain)->where('id', '<>', $storeId)->exists()) {
                $this->notify('error', gp247_language_render('admin.store.domain_exist'));

                return;
            }
            $values['domain'] = $domain;
            $this->store['domain'] = $domain;
        }

        // WHY: switching template runs removeStore()/setupStore(), which DELETE the
        // current template's homepage layout blocks + banners and reseed sample data
        // — destructive and irreversible (RISK-OPS-template-switch-data-loss). Never
        // write it with the other fields; defer behind the confirmation modal
        // (ADR admin-shell-rbac_template-switch-confirmation).
        $this->checkLimits($storeId, $values);
        $template = $values['template'] ?? '';
        unset($values['template']);

        DB::connection(GP247_DB_CONNECTION)->transaction(function () use ($storeId, $values): void {
            if ($values !== []) {
                AdminStore::where('id', $storeId)->update($values);
            }
            $this->saveDescriptions($storeId);
        });
        // A template waiting for its confirmation is not saved yet: it stays "changed".
        $this->loaded = array_diff_key($this->fingerprints(), $template === '' ? [] : ['store.template' => true]);

        $current = (string) (AdminStore::where('id', $storeId)->value('template') ?? '');
        if (in_array('template', $fields, true) && $template !== '' && $template !== $current) {
            // WHY: the modal is driven off this property (an Alpine bridge in the view
            // watches $wire.pendingTemplate), NOT a server dispatch('open-modal') —
            // Livewire wraps dispatched params so the modal's `$event.detail === name`
            // check would never match.
            $this->pendingTemplate = $template;
        }

        $this->notify('success', gp247_language_render('admin.setting_saved'));
    }

    /**
     * Refuse what the database cannot hold, at the field and before anything is written. An
     * e-mail is checked only when it changes: an old one never blocks the rest of the form.
     *
     * @param int|string $storeId
     * @param array<string, string> $values Store fields about to be written.
     * @return void
     * @throws ValidationException
     *
     * @aidlc-story US-admin-shell-website-info-limits
     */
    private function checkLimits($storeId, array $values): void
    {
        $rules = $names = $desc = [];
        foreach ($values as $field => $value) {
            $rules["store.$field"] = ['nullable', 'string', 'max:' . (self::LIMITS[$field] ?? 255)];
            $names["store.$field"] = gp247_language_render(match ($field) {
                'domain', 'template' => 'admin.store.' . $field,
                default => 'store.' . $field,
            });
        }
        if (isset($values['email']) && $values['email'] !== (string) (AdminStore::where('id', $storeId)->value('email') ?? '')) {
            $rules['store.email'][] = 'email';
        }
        $labels = ['name' => 'store.title', 'keyword' => 'store.keyword', 'description' => 'store.description', 'maintain_note' => 'admin.maintain.description_note'];
        foreach ($this->languages() as $code => $language) {
            foreach (self::DESC_LIMITS as $field => $limit) {
                $desc[$code][$field] = gp247_text_plain((string) ($this->desc[$code][$field] ?? ''));
                $rules["desc.$code.$field"] = ['nullable', 'string', 'max:' . $limit];
                $names["desc.$code.$field"] = gp247_language_render($labels[$field]) . ' (' . ($language->name ?? $code) . ')';
            }
        }

        $validator = Validator::make(['store' => $values, 'desc' => $desc], $rules, [], $names);
        if ($validator->fails()) {
            // The field may be in the tab of another language: say it where it is always seen too.
            $this->notify('error', $validator->errors()->first());

            throw new ValidationException($validator);
        }
    }

    /**
     * The maintenance message is printed as HTML: staff may format it, not run code in it.
     *
     * @param int|string $storeId
     * @return void
     * @throws ValidationException Before anything is written.
     *
     * @aidlc-story US-CMP-staff-html-no-active-content
     */
    private function checkStaffHtml($storeId): void
    {
        $administrator = AdminScreenAccess::administrator();
        $stored = AdminStoreDescription::where('store_id', $storeId)->get()->keyBy('lang');
        foreach (array_keys($this->languages()) as $code) {
            foreach (self::RICH_FIELDS as $field) {
                $html = (string) ($this->desc[$code][$field] ?? '');
                $this->desc[$code][$field] = StaffHtml::accept($html, (string) ($stored[$code]->{$field} ?? ''), $administrator, "desc.$code.$field");
            }
        }
    }

    /**
     * Upsert the per-language descriptions held in state, for active languages
     * only (a forged `desc.<lang>` for an inactive/unknown code is ignored).
     *
     * @param int|string $storeId
     * @return void
     */
    private function saveDescriptions($storeId): void
    {
        foreach (array_keys($this->languages()) as $code) {
            $row = $all = [];
            foreach (self::DESC_FIELDS as $field) {
                $value = (string) ($this->desc[$code][$field] ?? '');
                // WHY: rich HTML fields keep their markup (raw); plain-text fields are XSS-cleaned.
                $all[$field] = in_array($field, self::RICH_FIELDS, true) ? $value : gp247_text_plain($value);
                if ($this->changedOnScreen("desc.$code.$field", $value)) {
                    $row[$field] = $all[$field];
                }
            }

            if (!AdminStoreDescription::where('store_id', $storeId)->where('lang', $code)->exists()) {
                AdminStoreDescription::insert(['store_id' => $storeId, 'lang' => (string) $code] + $all);
            } elseif ($row !== []) {
                AdminStoreDescription::where('store_id', $storeId)->where('lang', $code)->update($row);
            }
        }
    }

    /**
     * Execute the deferred template switch after the admin confirms in the modal.
     * Runs the same activateTemplate() (removeStore + setupStore) the field used
     * to run directly on change, now gated behind explicit confirmation. The
     * "before change" registrants are asked first; a stop keeps the modal open with
     * the reason, and the person may confirm again with $skipPreChange.
     *
     * @param bool $skipPreChange The person chose to switch without a snapshot.
     * @return void
     * @throws \GP247\Core\AdminShell\Domain\AuthorizationException When denied.
     *
     * @aidlc-unit admin-shell-rbac
     * @aidlc-story US-AUI-008, US-PLG-pre-change-hook
     * @aidlc-adr admin-shell-rbac_template-switch-confirmation, system-cli_pre-change-registry
     */
    public function confirmTemplateSwitch(bool $skipPreChange = false): void
    {
        $this->authorizeAction('update');

        if ($this->pendingTemplate === null || $this->pendingTemplate === '') {
            return;
        }

        if (!$skipPreChange) {
            $current = (string) (AdminStore::where('id', $this->storeId())->value('template') ?? '');
            $outcome = (new PreChangeGate)->run(new PreChange(
                PreChange::TEMPLATE_SWITCH,
                ['store_id' => (string) $this->storeId()],
                $current,
                $this->pendingTemplate
            ));
            if (!$outcome->proceed()) {
                $this->preChangeBlocked = implode(' ', $outcome->reasons());
                return;
            }
        }

        $this->preChangeBlocked = null;
        $this->activateTemplate($this->pendingTemplate);
        $this->store['template'] = $this->pendingTemplate;
        $this->loaded['store.template'] = sha1($this->store['template']);
        $this->pendingTemplate = null; // closes the modal via the client bridge
        $this->notify('success', gp247_language_render('admin.setting_saved'));
    }

    /**
     * Abort a pending template switch: reset the bound value back to the persisted
     * template so the searchable-select ($wire.$watch) snaps the dropdown back to
     * the current template. Nothing destructive is executed.
     *
     * @return void
     *
     * @aidlc-unit admin-shell-rbac
     * @aidlc-story US-AUI-008
     * @aidlc-adr admin-shell-rbac_template-switch-confirmation
     */
    public function cancelTemplateSwitch(): void
    {
        $this->store['template'] = (string) (AdminStore::where('id', $this->storeId())->value('template') ?? '');
        $this->loaded['store.template'] = sha1($this->store['template']);
        $this->pendingTemplate = null; // closes the modal via the client bridge
        $this->preChangeBlocked = null;
    }

    /**
     * Switch the store to a different template by invoking the outgoing
     * template's `AppConfig::removeStore()` hook, then the new template's
     * `AppConfig::setupStore()` hook — the same install()/uninstall() pairing
     * each AppConfig uses for itself, and the same mechanism
     * `AdminStore::setUpDataDefault()` uses when a brand-new store is
     * provisioned — instead of only writing the `template` column directly.
     * setupStore() seeds home-page layout blocks and sample banners; skipping
     * removeStore() first would leave the outgoing template's blocks/banners
     * behind as orphaned data tied to a template the store no longer uses.
     *
     * @param string $key Template key (e.g. "Default", "Demo").
     * @return void
     */
    private function activateTemplate(string $key): void
    {
        $storeId = $this->storeId();

        // Read the *current* DB value before setupStore() below overwrites the
        // `template` column — this is the last point the outgoing key is known.
        $oldKey = (string) (AdminStore::where('id', $storeId)->value('template') ?? '');
        if ($oldKey !== '' && $oldKey !== $key) {
            $oldClassTemplate = 'App\\GP247\\Templates\\' . $oldKey . '\\AppConfig';
            if (class_exists($oldClassTemplate) && method_exists($oldClassTemplate, 'removeStore')) {
                (new $oldClassTemplate())->removeStore($storeId);
            }
        }

        $classTemplate = 'App\\GP247\\Templates\\' . $key . '\\AppConfig';

        if (class_exists($classTemplate) && method_exists($classTemplate, 'setupStore')) {
            (new $classTemplate())->setupStore($storeId);
        } else {
            // Fallback: no AppConfig::setupStore() hook for this template —
            // still persist the choice so the field stays usable.
            AdminStore::where('id', $storeId)->update(['template' => $key]);
        }
    }

    /**
     * Persist the Active toggle (Layer-2 gated).
     *
     * @return void
     * @throws \GP247\Core\AdminShell\Domain\AuthorizationException When denied.
     */
    public function updatedActive(): void
    {
        $this->authorizeAction('update');

        AdminStore::where('id', $this->storeId())->update(['active' => $this->active ? 1 : 0]);
        $this->notify('success', gp247_language_render('admin.setting_saved'));
    }

    /**
     * Whether `gp247/shop`'s currency table is actually queryable: the class must
     * be autoloadable AND the `shop_currency` table must exist. `gp247/shop` is a
     * mandatory composer dependency of this app, so its classes are always
     * autoloadable even when the site never ran `gp247:shop-install` (the command
     * that migrates the shop-specific tables) — checking only `class_exists()`
     * (or composer package presence) would still crash on a fresh core-only site
     * (NFR-MAINT-001). The table check is the only reliable signal.
     *
     * @return bool
     */
    private function shopCurrencyAvailable(): bool
    {
        if (!class_exists(\GP247\Shop\Models\ShopCurrency::class)) {
            return false;
        }

        return \Illuminate\Support\Facades\Schema::connection(GP247_DB_CONNECTION)
            ->hasTable(GP247_DB_PREFIX . 'shop_currency');
    }

    /**
     * Whether `gp247/front`'s template list is actually queryable. Mirrors
     * {@see shopCurrencyAvailable()}: `gp247/front` is a mandatory composer
     * dependency, so its helpers are always autoloadable even when the site
     * never ran `gp247:front-install` (the command that migrates the
     * front-specific tables and seeds the template list). Without the table
     * check, a core-only site would still show a template option (built from
     * the empty `admin_config` "Templates" group) even though front was never
     * installed (NFR-MAINT-001). `front_layout_block` — which stores each
     * homepage layout block against its owning `template` — is created by
     * that same install migration, so its presence is a reliable, template-
     * relevant install marker (unlike an unrelated table such as banners).
     *
     * @return bool
     */
    private function frontTemplateAvailable(): bool
    {
        if (!function_exists('gp247_front_get_all_template_installed')) {
            return false;
        }

        return \Illuminate\Support\Facades\Schema::connection(GP247_DB_CONNECTION)
            ->hasTable(GP247_DB_PREFIX . 'front_layout_block');
    }

    /**
     * @return View
     */
    public function render(): View
    {
        $languages = $this->languages();

        $languageOptions = [];
        foreach ($languages as $code => $lang) {
            $languageOptions[$code] = $lang->name;
        }

        // Currency needs gp247/shop; template needs gp247/front (empty = row hidden).
        $currencyOptions = $this->shopCurrencyAvailable()
            ? (array) \GP247\Shop\Models\ShopCurrency::getCodeActive()
            : [];

        $templateOptions = $this->frontTemplateAvailable()
            ? (array) gp247_front_get_all_template_installed()
            : [];

        return view('gp247-admin::livewire.website-info', [
            'languages' => $languages,
            'mediaFields' => self::MEDIA,
            'fields' => self::FIELDS,
            'languageOptions' => $languageOptions,
            'currencyOptions' => $currencyOptions,
            'templateOptions' => $templateOptions,
            // WHY isRootScope() (not storeId===ROOT): domain is editable only in ROOT
            // context (the ROOT admin editing ROOT); a bound store-admin (non-root
            // context) never sees it (mod 20260905T230324, RISK-SEC-website-info-domain-hijack).
            'isRoot' => $this->isRootScope(),
            'lockedFields' => $this->canEditIdentity() ? [] : self::IDENTITY,
        ])->layout('gp247-admin::layouts.admin', ['title' => gp247_language_render('admin.store.title')]);
    }
}
