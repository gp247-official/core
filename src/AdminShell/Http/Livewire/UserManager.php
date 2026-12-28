<?php

namespace GP247\Core\AdminShell\Http\Livewire;

use GP247\Core\AdminShell\Domain\AuthorizationException;
use GP247\Core\AdminShell\Domain\ProtectedRecordException;
use GP247\Core\AdminShell\Infrastructure\HasValidationLabels;
use GP247\Core\AdminShell\Infrastructure\ResourcePanel;
use GP247\Core\AdminShell\Infrastructure\UniqueIgnoringCase;
use GP247\Core\Controllers\PasswordValidationTrait;
use GP247\Core\Models\AdminPermission;
use GP247\Core\Models\AdminRole;
use GP247\Core\Models\AdminUser;
use GP247\Core\Support\StepUp\Concerns\ConfirmsAccessChange;
use Illuminate\Contracts\View\View;

/**
 * Two-panel user manager (ADR-005): add/edit form left + live list right.
 * Extends ResourcePanel; avatar (LFM), status, role and direct-permission
 * assignment are included inline. The current user and GP247_GUARD_ADMIN are
 * protected: they cannot be opened, saved or deleted here (your own account is edited
 * in the account settings). Gated by `admin_user`; saving and deleting are for
 * administrators only. The username is fixed once the account exists; username and
 * email are unique whatever the letter case and are stored as typed.
 *
 * @aidlc-unit admin-shell-rbac
 * @aidlc-story US-RBAC-003, US-RBAC-management-administrator-only
 * @aidlc-adr ADR-001, ADR-005, ADR-007
 */
class UserManager extends ResourcePanel
{
    use PasswordValidationTrait;
    use HasValidationLabels;
    use ConfirmsAccessChange;

    protected ?string $permission = 'admin_user';

    /**
     * Keep list state (page/keyword/sort) and the edited record on screen when
     * editing/saving, instead of remounting via route navigation.
     *
     * @var bool
     * @aidlc-story US-AUI-two-panel-state-preservation
     * @aidlc-adr ADR-admin-shell-rbac-two-panel-state-preservation
     */
    protected bool $keepStateOnSave = true;

    /**
     * Raw password (before gp247_clean) saved in save() and used in persist().
     *
     * @var string
     */
    private string $rawPassword = '';

    /**
     * @return \Illuminate\Database\Eloquent\Builder
     */
    protected function baseQuery()
    {
        return AdminUser::with(['roles', 'permissions']);
    }

    /**
     * @return array<int, string>
     */
    protected function searchable(): array
    {
        return ['name', 'username'];
    }

    /**
     * Language keys naming the searched columns (shown in the search box).
     *
     * @return array<string, string>
     *
     * @aidlc-story US-admin-shell-list-search-scope-hint
     */
    protected function searchLabels(): array
    {
        return [
            'name' => 'admin.user.name',
            'username' => 'admin.user.username',
        ];
    }

    /**
     * @return array<int, string>
     */
    protected function sortableColumns(): array
    {
        return ['username', 'name', 'status'];
    }

    /**
     * @return array<int, string>
     */
    protected function defaultSort(): array
    {
        return ['created_at', 'desc'];
    }

    /**
     * @return string
     */
    protected function panelView(): string
    {
        return 'gp247-admin::livewire.user-manager';
    }

    /**
     * @return string
     */
    protected function pageTitle(): string
    {
        return gp247_language_render('admin.user.title');
    }

    /**
     * @return string
     */
    protected function baseRoute(): string
    {
        return 'admin_user.index';
    }

    /**
     * @return array<string, mixed>
     */
    protected function formDefaults(): array
    {
        return ['name' => '', 'username' => '', 'email' => '', 'password' => '', 'avatar' => '', 'status' => 1, 'roles' => [], 'permissions' => []];
    }

    /**
     * @param AdminUser $model
     * @return array<string, mixed>
     */
    protected function fillForm($model): array
    {
        $user = AdminUser::with(['roles', 'permissions'])->find($model->id);

        return [
            'name'        => (string) $user->name,
            'username'    => (string) $user->username,
            'email'       => (string) $user->email,
            'password'    => '',
            'avatar'      => (string) ($user->avatar ?? ''),
            'status'      => (int) $user->status,
            'roles'       => $user->roles->pluck('id')->map(fn ($i) => (string) $i)->all(),
            'permissions' => $user->permissions->pluck('id')->map(fn ($i) => (string) $i)->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        $model = new AdminUser();
        $table = $model->getTable();
        $connection = $model->getConnectionName();

        $rules = [
            'form.name'     => ['nullable', 'string', 'max:100'],
            'form.email'    => ['required', 'string', 'email', 'max:150', new UniqueIgnoringCase($table, 'email', $this->editingId, $connection)],
            'form.avatar'   => ['nullable', 'string', 'max:255'],
            'form.password'    => $this->editingId === null ? $this->rulePassword() : $this->rulePasswordNullable(),
            'form.roles'       => ['array'],
            'form.permissions' => ['array'],
        ];

        // WHY: the username is fixed once the account exists, so it is only checked on create.
        if ($this->editingId === null) {
            $rules['form.username'] = ['required', 'string', 'min:3', 'max:100', 'regex:/^([0-9A-Za-z@._]+)$/', new UniqueIgnoringCase($table, 'username', null, $connection)];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return array_merge($this->localizedRuleMessages(), [
            'form.username.regex' => 'The username may only contain letters, numbers, @, dot and underscore.',
        ]);
    }

    /**
     * Reuse the existing v1 user label keys for validator attributes.
     *
     * @return array<string, string>
     */
    protected function attributeLabels(): array
    {
        return [
            'form.name' => 'admin.user.name',
            'form.username' => 'admin.user.username',
            'form.email' => 'admin.user.email',
            'form.avatar' => 'admin.user.avatar',
            'form.password' => 'admin.user.password',
            'form.roles' => 'admin.user.roles',
            'form.permissions' => 'admin.user.permission',
        ];
    }

    /**
     * Skip editing the currently logged-in user (use profile/setting instead)
     * and skip protected users.
     *
     * @param int|string $id
     * @return void
     */
    public function editRow($id): void
    {
        if (!$this->canEditRecord($id)) {
            return;
        }

        parent::editRow($id);
    }

    /**
     * Capture raw password before gp247_clean strips special characters.
     *
     * WHY: the password must stay in $this->form until parent::save() runs
     * validate() (otherwise the "required" rule would fail even when the user
     * entered one). It is cleared in `finally` — regardless of success or
     * validation failure — so it is never echoed back into the re-rendered form.
     *
     * @return void
     */
    public function save(): void
    {
        $this->rawPassword = (string) ($this->form['password'] ?? '');

        try {
            parent::save();
        } finally {
            // While the "confirm it is you" box is open the form is not saved yet: keep it as typed.
            if (!$this->stepUpOpen) {
                $this->form['password'] = '';
            }
        }
    }

    /**
     * @return string
     */
    protected function stepUpView(): string
    {
        return $this->panelView();
    }

    /**
     * A new account, or another password for one, is a way in: ask who is saving.
     *
     * @return bool
     *
     * @aidlc-story US-RBAC-confirm-password-before-access-change
     */
    protected function confirmsSave(): bool
    {
        return $this->requireStepUp('save');
    }

    /**
     * @param array<string, mixed> $data
     * @return void
     * @throws AuthorizationException When the edited account is protected.
     */
    protected function persist(array $data): void
    {
        if ($this->editingId !== null && !$this->canEditRecord($this->editingId)) {
            // WHY: mount() and editRow() already refuse protected accounts; this is the
            // last line in case another path ever sets the edited id.
            throw AuthorizationException::fromReason('protected_record');
        }

        $existing = $this->editingId !== null ? AdminUser::findOrFail($this->editingId) : null;
        $username = $existing !== null ? (string) $existing->username : (string) $data['username'];
        $name = trim((string) ($data['name'] ?? ''));

        $attributes = [
            'name'     => $name !== '' ? $name : $username,
            'email'    => (string) $data['email'],
            'avatar'   => $data['avatar'] ?? '',
            'status'   => empty($data['status']) ? 0 : 1,
        ];
        if ($existing === null) {
            $attributes['username'] = $username;
        }

        if ($this->rawPassword !== '') {
            $attributes['password'] = gp247_password_hash($this->rawPassword);
        }

        if ($existing === null) {
            $user = AdminUser::createUser($attributes);
            // ResourcePanel create contract: expose the new id so save() edits it in place.
            $this->editingId = (string) $user->id;
        } else {
            $user = $existing;
            $user->update($attributes);
        }

        if (in_array((string) $user->id, array_map('strval', defined('GP247_GUARD_ADMIN') ? (array) GP247_GUARD_ADMIN : []), true)) {
            return;
        }

        $roles       = array_map('intval', $data['roles'] ?? []);
        $permissions = array_map('intval', $data['permissions'] ?? []);

        // Brownfield rule: administrator or view.all grants everything, so any other role or
        // directly-assigned permission is redundant and is cleared. WHY by slug: built-in roles
        // are identified by slug (AdminRole::BUILT_IN_SLUGS); their ids differ on some sites.
        $builtIn = AdminRole::whereIn('slug', AdminRole::BUILT_IN_SLUGS)->pluck('id', 'slug')->map(fn ($id) => (int) $id);
        foreach (AdminRole::BUILT_IN_SLUGS as $slug) {
            if ($builtIn->has($slug) && in_array($builtIn[$slug], $roles, true)) {
                $roles       = [$builtIn[$slug]];
                $permissions = [];
                break;
            }
        }

        $user->roles()->sync($roles);
        $user->permissions()->sync($permissions);
    }

    /**
     * @param int|string $id
     * @return void
     */
    protected function deleteModel($id): void
    {
        $model = AdminUser::find($id);
        if ($model === null) {
            return;
        }
        if (!$this->canEditRecord($model->id)) {
            throw ProtectedRecordException::because((string) $model->id === (string) admin()->user()?->id
                ? 'admin.rbac.cannot_delete_self'
                : 'admin.rbac.root_account_protected');
        }

        $model->delete();
    }

    /**
     * Roles, permissions and admin accounts grant power: only an administrator writes here.
     *
     * @return bool
     *
     * @aidlc-story US-RBAC-management-administrator-only
     */
    protected function writesRequireAdministrator(): bool
    {
        return true;
    }

    /**
     * Protected accounts (root, yourself) are never opened in the form, by row or by link.
     *
     * @param int|string $id
     * @return bool
     *
     * @aidlc-story US-RBAC-management-administrator-only
     */
    protected function canEditRecord($id): bool
    {
        // WHY the stored id: the id column compares case-insensitively (and ignores trailing
        // spaces) on MySQL, so "au-aaaaa" finds the root account; check the id the row really has.
        $stored = AdminUser::find($id)?->id ?? $id;

        return !in_array((string) $stored, $this->protectedIds(), true);
    }

    /**
     * @return array<int, string> Ids that must not be edited/deleted: guarded admins + self.
     */
    public function protectedIds(): array
    {
        $guard = defined('GP247_GUARD_ADMIN') ? array_map('strval', (array) GP247_GUARD_ADMIN) : [];
        $self  = admin()->user()?->id;

        return $self !== null ? array_merge($guard, [(string) $self]) : $guard;
    }

    /**
     * @return View
     */
    public function render(): View
    {
        return view($this->panelView(), [
            'rows'              => $this->rows(),
            'protectedIds'      => $this->protectedIds(),
            'roleOptions'       => AdminRole::orderBy('name')->get(['id', 'name'])
                ->map(fn ($r) => ['id' => (string) $r->id, 'label' => (string) $r->name])
                ->all(),
            'permissionOptions' => AdminPermission::orderBy('name')->get(['id', 'name'])
                ->map(fn ($p) => ['id' => (string) $p->id, 'label' => (string) $p->name])
                ->all(),
        ])->layout('gp247-admin::layouts.admin', ['title' => $this->pageTitle()]);
    }
}
