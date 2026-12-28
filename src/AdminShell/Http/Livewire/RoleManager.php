<?php

namespace GP247\Core\AdminShell\Http\Livewire;

use GP247\Core\AdminShell\Domain\ProtectedRecordException;
use GP247\Core\AdminShell\Infrastructure\HasValidationLabels;
use GP247\Core\AdminShell\Infrastructure\ResourcePanel;
use GP247\Core\AdminShell\Infrastructure\UniqueIgnoringCase;
use GP247\Core\Models\AdminPermission;
use GP247\Core\Models\AdminRole;
use GP247\Core\Models\AdminUser;
use GP247\Core\Support\StepUp\Concerns\ConfirmsAccessChange;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;

/**
 * Two-panel role manager (ADR-005): add/edit form left + live list right.
 * Extends ResourcePanel; permission and user assignment pickers are included
 * inline. Gated by `admin_role`; saving and deleting are for administrators only.
 * Built-in roles (administrator, view.all) keep their slug and cannot be deleted; their
 * name, permissions and members can change. Nobody can take themselves, or the root
 * account, out of the administrator role.
 *
 * @aidlc-unit admin-shell-rbac
 * @aidlc-story US-RBAC-003, US-RBAC-management-administrator-only
 * @aidlc-adr ADR-001, ADR-005, ADR-007
 */
class RoleManager extends ResourcePanel
{
    use HasValidationLabels;
    use ConfirmsAccessChange;

    protected ?string $permission = 'admin_role';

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
     * @return \Illuminate\Database\Eloquent\Builder
     */
    protected function baseQuery()
    {
        return AdminRole::with(['permissions']);
    }

    /**
     * @return array<int, string>
     */
    protected function searchable(): array
    {
        return ['name', 'slug'];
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
            'name' => 'admin.role.name',
            'slug' => 'admin.role.slug',
        ];
    }

    /**
     * @return array<int, string>
     */
    protected function sortableColumns(): array
    {
        return ['name', 'slug'];
    }

    /**
     * @return string
     */
    protected function panelView(): string
    {
        return 'gp247-admin::livewire.role-manager';
    }

    /**
     * @return string
     */
    protected function pageTitle(): string
    {
        return gp247_language_render('admin.role.title');
    }

    /**
     * @return string
     */
    protected function baseRoute(): string
    {
        return 'admin_role.index';
    }

    /**
     * @return array<string, mixed>
     */
    protected function formDefaults(): array
    {
        return ['name' => '', 'slug' => '', 'permissions' => [], 'administrators' => []];
    }

    /**
     * @param AdminRole $model
     * @return array<string, mixed>
     */
    protected function fillForm($model): array
    {
        $role = AdminRole::with(['permissions', 'administrators'])->find($model->id);

        return [
            'name'           => (string) $role->name,
            'slug'           => (string) $role->slug,
            'permissions'    => $role->permissions->pluck('id')->map(fn ($i) => (string) $i)->all(),
            'administrators' => $role->administrators->pluck('id')->map(fn ($i) => (string) $i)->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        $model = new AdminRole();
        $table = $model->getTable();
        $connection = $model->getConnectionName();

        return [
            'form.name'           => ['required', 'string', 'max:50', new UniqueIgnoringCase($table, 'name', $this->editingId, $connection)],
            'form.slug'           => $this->slugRules($table, $connection),
            'form.permissions'    => ['array'],
            'form.permissions.*'  => ['string'],
            'form.administrators' => ['array'],
            'form.administrators.*' => ['string'],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return array_merge($this->localizedRuleMessages(), [
            'form.slug.regex' => 'The slug may only contain lower-case letters, numbers, dot, dash and underscore.',
        ]);
    }

    /**
     * Reuse the existing v1 role label keys for validator attributes.
     *
     * @return array<string, string>
     */
    protected function attributeLabels(): array
    {
        return [
            'form.name' => 'admin.role.name',
            'form.slug' => 'admin.role.slug',
            'form.permissions' => 'admin.role.permissions',
            'form.administrators' => 'admin.role.users_in_role',
        ];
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
     * Store slugs in lower case, and keep a built-in role's slug whatever the form says.
     *
     * @return void
     *
     * @aidlc-story US-RBAC-003
     */
    public function save(): void
    {
        $stored = $this->storedRole();
        $slug = trim((string) ($this->form['slug'] ?? ''));
        // WHY keep an unchanged slug as stored: a plugin may have created it with capitals and
        // check it by exact slug; only a new or changed slug follows the lower-case rule.
        $this->form['slug'] = ($stored !== null && ($stored->isBuiltIn() || $slug === (string) $stored->slug))
            ? (string) $stored->slug
            : mb_strtolower($slug);

        parent::save();
    }

    /**
     * @return string
     */
    protected function stepUpView(): string
    {
        return $this->panelView();
    }

    /**
     * Members added to the administrator role get everything: ask who is saving.
     *
     * @return bool
     *
     * @aidlc-story US-RBAC-confirm-password-before-access-change
     */
    protected function confirmsSave(): bool
    {
        $role = $this->storedRole();
        if ($role?->slug !== 'administrator') {
            return true;
        }
        // An answer nobody can give is said before the password is asked.
        $this->assertAdministratorsKept($role, array_map('strval', (array) ($this->form['administrators'] ?? [])));

        return $this->requireStepUp('save');
    }

    /**
     * @return AdminRole|null The role being edited, as stored.
     */
    private function storedRole(): ?AdminRole
    {
        return $this->editingId !== null ? AdminRole::find($this->editingId) : null;
    }

    /**
     * Slug rules: 1-50 lower-case letters, digits, dot, dash, underscore; an unchanged slug
     * of an existing role is accepted as stored.
     *
     * @param string      $table
     * @param string|null $connection
     * @return array<int, mixed>
     *
     * @aidlc-story US-RBAC-003
     */
    private function slugRules(string $table, ?string $connection): array
    {
        $rules = ['required', 'string', 'max:50', new UniqueIgnoringCase($table, 'slug', $this->editingId, $connection)];
        if ((string) ($this->form['slug'] ?? '') !== (string) $this->storedRole()?->slug) {
            $rules[] = 'regex:/^[a-z0-9._-]{1,50}$/';
        }

        return $rules;
    }

    /**
     * @param array<string, mixed> $data
     * @return void
     * @throws ValidationException When the members would demote yourself or the root account.
     */
    protected function persist(array $data): void
    {
        $role = $this->editingId !== null ? AdminRole::findOrFail($this->editingId) : null;
        $members = array_map('strval', $data['administrators'] ?? []);

        if ($role !== null && $role->slug === 'administrator') {
            $this->assertAdministratorsKept($role, $members);
        }

        $attributes = ['name' => $data['name'], 'slug' => $role?->isBuiltIn() ? $role->slug : $data['slug']];

        if ($role !== null) {
            $role->update($attributes);
        } else {
            $role = AdminRole::create($attributes);
            // ResourcePanel create contract: expose the new id so save() edits it in place.
            $this->editingId = (string) $role->id;
        }

        $role->permissions()->sync($data['permissions'] ?? []);
        $role->administrators()->sync($members);
    }

    /**
     * Refuse member lists that take you, or the root account, out of the administrator
     * role. Together with "only an administrator writes here", this keeps at least one
     * active administrator: the one saving stays in the role.
     *
     * @param AdminRole          $role    The administrator role being saved.
     * @param array<int, string> $members Member ids submitted by the form.
     * @return void
     * @throws ValidationException
     *
     * @aidlc-story US-RBAC-management-administrator-only
     */
    private function assertAdministratorsKept(AdminRole $role, array $members): void
    {
        $current = $role->administrators()->pluck('id')->map(fn ($id) => (string) $id)->all();
        $self = admin()->user()?->id;
        $root = defined('GP247_GUARD_ADMIN') ? array_map('strval', (array) GP247_GUARD_ADMIN) : [];

        foreach (array_merge($self !== null ? [(string) $self] : [], $root) as $kept) {
            if (in_array($kept, $current, true) && !in_array($kept, $members, true)) {
                throw ValidationException::withMessages([
                    'form.administrators' => gp247_language_render('admin.rbac.cannot_remove_administrator'),
                ]);
            }
        }
    }

    /**
     * @param int|string $id
     * @return void
     * @throws ProtectedRecordException When the role is built in.
     */
    protected function deleteModel($id): void
    {
        $model = AdminRole::find($id);
        if ($model === null) {
            return;
        }
        if ($model->isBuiltIn()) {
            throw ProtectedRecordException::because('admin.rbac.built_in_role_protected');
        }

        $model->delete();
    }

    /**
     * @return array<int, int> Ids of the built-in roles (delete is hidden for them).
     */
    public function guardedIds(): array
    {
        return AdminRole::whereIn('slug', AdminRole::BUILT_IN_SLUGS)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * @return View
     */
    public function render(): View
    {
        return view($this->panelView(), [
            'rows'        => $this->rows(),
            'guardedIds'  => $this->guardedIds(),
            'slugLocked'  => $this->editingId !== null && (bool) AdminRole::find($this->editingId)?->isBuiltIn(),
            'permOptions' => AdminPermission::orderBy('name')->get(['id', 'name', 'slug'])
                ->map(fn ($p) => ['id' => (string) $p->id, 'label' => $p->name . ' (' . $p->slug . ')'])
                ->all(),
            'userOptions' => AdminUser::orderBy('name')->get(['id', 'name'])
                ->map(fn ($u) => ['id' => (string) $u->id, 'label' => (string) $u->name])
                ->all(),
        ])->layout('gp247-admin::layouts.admin', ['title' => $this->pageTitle()]);
    }
}
