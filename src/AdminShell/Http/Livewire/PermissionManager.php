<?php

namespace GP247\Core\AdminShell\Http\Livewire;

use GP247\Core\AdminShell\Infrastructure\HasValidationLabels;
use GP247\Core\AdminShell\Infrastructure\ResourcePanel;
use GP247\Core\AdminShell\Infrastructure\UniqueIgnoringCase;
use GP247\Core\Models\AdminPermission;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * Two-panel permission manager (ADR-005): add/edit form left + live list right.
 * Extends ResourcePanel so list/search/sort/delete are shared. The URI picker
 * (route groups + filter) is included inline. Gated by `admin_permission`; saving
 * and deleting are for administrators only.
 *
 * @aidlc-unit admin-shell-rbac
 * @aidlc-story US-RBAC-003, US-RBAC-management-administrator-only
 * @aidlc-adr ADR-001, ADR-005, ADR-007, ADR-admin-shell-rbac-permission-route-picker-scoping
 */
class PermissionManager extends ResourcePanel
{
    use HasValidationLabels;

    protected ?string $permission = 'admin_permission';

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
        return AdminPermission::query();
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
            'name' => 'admin.permission.name',
            'slug' => 'admin.permission.slug',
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
        return 'gp247-admin::livewire.permission-manager';
    }

    /**
     * @return string
     */
    protected function pageTitle(): string
    {
        return gp247_language_render('admin.permission.title');
    }

    /**
     * @return string
     */
    protected function baseRoute(): string
    {
        return 'admin_permission.index';
    }

    /**
     * @return array<string, mixed>
     */
    protected function formDefaults(): array
    {
        return ['name' => '', 'slug' => '', 'http_uri' => []];
    }

    /**
     * @param AdminPermission $model
     * @return array<string, mixed>
     */
    protected function fillForm($model): array
    {
        return [
            'name'     => (string) $model->name,
            'slug'     => (string) $model->slug,
            // WHY trim: an entry saved as "GET::a, ANY::b" must match its picker option exactly.
            'http_uri' => array_values(array_filter(array_map('trim', explode(',', (string) $model->http_uri)), fn ($e) => $e !== '')),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        $model = new AdminPermission();
        $table = $model->getTable();
        $connection = $model->getConnectionName();

        return [
            'form.name'      => ['required', 'string', 'max:50', new UniqueIgnoringCase($table, 'name', $this->editingId, $connection)],
            'form.slug'      => $this->slugRules($table, $connection),
            'form.http_uri'  => ['array'],
            'form.http_uri.*'=> ['string'],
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
     * Reuse the existing v1 permission label keys for validator attributes.
     *
     * @return array<string, string>
     */
    protected function attributeLabels(): array
    {
        return [
            'form.name' => 'admin.permission.name',
            'form.slug' => 'admin.permission.slug',
            'form.http_uri' => 'admin.permission.allowed_routes',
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
     * Store the slug in lower case.
     *
     * @return void
     *
     * @aidlc-story US-RBAC-003
     */
    public function save(): void
    {
        $slug = trim((string) ($this->form['slug'] ?? ''));
        // WHY keep an unchanged slug as stored: a plugin may have created it with capitals and
        // check it by exact slug; only a new or changed slug follows the lower-case rule.
        $this->form['slug'] = $slug === (string) $this->storedPermission()?->slug ? $slug : mb_strtolower($slug);

        parent::save();
    }

    /**
     * @return AdminPermission|null The permission being edited, as stored.
     */
    private function storedPermission(): ?AdminPermission
    {
        return $this->editingId !== null ? AdminPermission::find($this->editingId) : null;
    }

    /**
     * Slug rules: 1-50 lower-case letters, digits, dot, dash, underscore; an unchanged slug
     * of an existing permission is accepted as stored.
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
        if ((string) ($this->form['slug'] ?? '') !== (string) $this->storedPermission()?->slug) {
            $rules[] = 'regex:/^[a-z0-9._-]{1,50}$/';
        }

        return $rules;
    }

    /**
     * @param array<string, mixed> $data
     * @return void
     */
    protected function persist(array $data): void
    {
        $data['http_uri'] = implode(',', $data['http_uri'] ?? []);

        if ($this->editingId !== null) {
            AdminPermission::where('id', $this->editingId)->update($data);

            return;
        }

        $created = AdminPermission::create($data);
        // ResourcePanel create contract: expose the new id so save() edits it in place.
        $this->editingId = (string) $created->id;
    }

    /**
     * @param int|string $id
     * @return void
     */
    protected function deleteModel($id): void
    {
        $model = AdminPermission::find($id);
        if ($model !== null) {
            $model->delete();
        }
    }

    /**
     * Flat list of route options for the searchable-select component, plus one
     * "custom" option for every saved http_uri entry that is not a known route (a
     * removed plugin, a hand-written pattern). WHY: the picker keeps only ids it has
     * options for, so without this an unknown entry would be dropped silently as soon
     * as another chip changes (ADR-admin-shell-rbac-permission-route-picker-scoping).
     *
     * @return array<int, array{id:string, label:string}>
     *
     * @aidlc-story US-RBAC-003
     */
    public function getRouteOptionsProperty(): array
    {
        $flat = [];
        foreach ($this->routeGroups as $routes) {
            foreach ($routes as $r) {
                $flat[$r['uri']] = ['id' => $r['uri'], 'label' => $r['method'] . '  ' . $r['path']];
            }
        }

        foreach ((array) ($this->form['http_uri'] ?? []) as $saved) {
            $saved = trim((string) $saved);
            if ($saved !== '' && !isset($flat[$saved])) {
                $flat[$saved] = ['id' => $saved, 'label' => gp247_language_render('admin.rbac.custom_route') . ': ' . $saved];
            }
        }

        return array_values($flat);
    }

    /**
     * Build the admin route list grouped by prefix for the URI picker.
     *
     * Route classification (ADR-admin-shell-rbac-permission-route-picker-scoping):
     * - Always-allow util routes (login/logout/forgot/deny/locale) are default pass-through
     *   (Permission::listPath/RouteDefaultPassThrough) — never gated — so they are hidden entirely.
     * - The third-party LFM file manager (`uploads/*`) performs destructive operations over GET and is
     *   gated as ONE unit via viewWithoutToMessage() + the group wildcard ANY::<prefix>/uploads/* (the
     *   seeded `file.full`). Only that wildcard is exposed (individual sub-routes are noise), which keeps
     *   the seeded permission visible/editable. This restores v1 behaviour lost in the TailAdmin cutover.
     *
     * Display-only: this builder does not affect runtime enforcement (PermissionMiddleware/passRequest).
     *
     * @return array<string, array<int, array{uri:string, method:string, path:string}>>
     */
    public function getRouteGroupsProperty(): array
    {
        $prefix   = defined('GP247_ADMIN_PREFIX') ? GP247_ADMIN_PREFIX : '';
        $prefixed = static fn ($w) => ($prefix ? $prefix . '/' : '') . $w;

        $alwaysAllow  = array_map($prefixed, ['login', 'logout', 'forgot', 'deny', 'locale']);
        $wildcardOnly = array_map($prefixed, ['uploads']);

        $groups = [];
        foreach (Route::getRoutes() as $route) {
            if (! Str::startsWith($route->uri(), (string) $prefix)) {
                continue;
            }
            if (Str::startsWith($route->uri(), $alwaysAllow)) {
                continue;
            }

            $group = ltrim((string) $route->getPrefix(), '/') ?: $prefix;
            $groups[$group]['__wildcard'] = ['uri' => 'ANY::' . $group . '/*', 'method' => 'ANY', 'path' => $group . '/*'];

            // Gated-as-a-unit groups (LFM uploads) keep only the wildcard above; drop per-method entries.
            if (Str::startsWith($route->uri(), $wildcardOnly)) {
                continue;
            }

            foreach ($route->methods() as $method) {
                if ($method === 'HEAD') {
                    continue;
                }
                $groups[$group][$method . '::' . $route->uri()] = [
                    'uri'    => $method . '::' . $route->uri(),
                    'method' => $method,
                    'path'   => $route->uri(),
                ];
            }
        }

        ksort($groups);

        return array_map('array_values', $groups);
    }

    /**
     * @return View
     */
    public function render(): View
    {
        return view($this->panelView(), [
            'rows'         => $this->rows(),
            'routeOptions' => $this->routeOptions,
        ])->layout('gp247-admin::layouts.admin', ['title' => $this->pageTitle()]);
    }
}
