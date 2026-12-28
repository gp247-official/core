<?php

namespace GP247\Core\AdminShell\Http\Livewire;

use GP247\Core\AdminShell\Infrastructure\FormComponent;
use GP247\Core\AdminShell\Infrastructure\HasValidationLabels;
use GP247\Core\Models\AdminCustomField;
use GP247\Core\Models\AdminCustomFieldDetail;
use Illuminate\Contracts\View\View;

/**
 * Create/edit form for a custom field (ADR-001/005): the entity type it attaches
 * to, a slugified code, label, options/default, and required/status flags. Gated
 * by `admin_custom_field`.
 *
 * @aidlc-unit admin-shell-rbac
 * @aidlc-story US-RBAC-003
 * @aidlc-adr ADR-001, ADR-005
 */
class CustomFieldForm extends FormComponent
{
    use HasValidationLabels;

    protected ?string $permission = 'admin_custom_field';

    /** @var array<string, mixed> */
    public array $form = [
        'type' => '',
        'code' => '',
        'name' => '',
        'option' => '',
        'default' => '',
        'required' => 0,
        'status' => 1,
    ];

    /**
     * @param string|null $id Custom field id to edit; null to create.
     * @return void
     */
    public function mount(?string $id = null): void
    {
        parent::mount();

        if ($id !== null) {
            $field = AdminCustomField::findOrFail($id);
            $this->editingId = (string) $field->id;
            $this->form = [
                'type' => $field->type,
                'code' => $field->code,
                'name' => $field->name,
                'option' => (string) $field->option,
                'default' => (string) $field->default,
                'required' => (int) $field->required,
                'status' => (int) $field->status,
            ];
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        return [
            'form.type' => ['required', 'string', 'max:100', $this->knownTypeRule(), $this->keptWhenUsedRule('type')],
            'form.code' => ['required', 'string', 'max:100', $this->uniqueCodePerTypeRule()],
            'form.name' => ['required', 'string', 'max:250'],
            'form.option' => ['nullable', 'string', 'in:text,textarea,number,date,month,week,time,email,password,url,color,select,radio,checkbox', $this->keptWhenUsedRule('option')],
            // max:250 mirrors the DB column (VARCHAR(250)) so a long option set is
            // rejected with a message instead of being silently truncated on save.
            'form.default' => ['nullable', 'string', 'max:250', $this->optionDefaultRule()],
        ];
    }

    /**
     * Reuse the existing v1 custom-field label keys for validator attributes.
     *
     * @return array<string, string>
     */
    protected function attributeLabels(): array
    {
        return [
            'form.type' => 'admin.custom_field.type',
            'form.code' => 'admin.custom_field.code',
            'form.name' => 'admin.custom_field.name',
            'form.option' => 'admin.custom_field.option',
            'form.default' => 'admin.custom_field.default',
        ];
    }

    /**
     * Multi-choice option types (select/radio/checkbox) store their choices as a
     * JSON object {"value":"label"}. The key/value editor produces this shape, but
     * validate it defensively: a non-empty object, with non-empty and unique keys.
     *
     * @return \Closure Validation closure: fn(string $attribute, mixed $value, \Closure $fail): void
     *
     * @aidlc-unit admin-shell
     * @aidlc-story US-UI-007
     */
    protected function optionDefaultRule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            if (! in_array($this->form['option'] ?? '', ['select', 'radio', 'checkbox'], true)) {
                return; // Scalar option types treat `default` as a free-form default value.
            }

            $decoded = json_decode((string) $value, true);
            if (! is_array($decoded) || $decoded === []) {
                $fail(gp247_language_render('admin.custom_field.option_key_required'));

                return;
            }

            $keys = array_map('strval', array_keys($decoded));
            foreach ($keys as $key) {
                if (trim($key) === '') {
                    $fail(gp247_language_render('admin.custom_field.option_key_required'));

                    return;
                }
            }

            if (count($keys) !== count(array_unique($keys))) {
                $fail(gp247_language_render('admin.custom_field.option_key_duplicate'));
            }
        };
    }

    /**
     * Tables a field may be made for: those with a form that shows custom fields first, then the
     * other tables (a plugin may read them with gp247_custom_field_list()).
     *
     * @return array<int, string>
     *
     * @aidlc-story US-SADM-small-form-guards
     */
    private function types(): array
    {
        $tables = array_map('strval', gp247_custom_field_get_tables());
        $supported = array_map('strval', (array) config('gp247-config.admin.custom_field_types', []));

        return array_values(array_unique(array_merge(array_intersect($supported, $tables), $tables)));
    }

    /**
     * A field for something that is not a table of the site would never show anywhere.
     *
     * @return \Closure Validation closure: fn(string $attribute, mixed $value, \Closure $fail): void
     *
     * @aidlc-story US-SADM-small-form-guards
     */
    private function knownTypeRule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            $tables = $this->types();
            // WHY []: the table list could not be read (gp247_custom_field_get_tables() reports it).
            if ($tables === [] || in_array((string) $value, $tables, true)) {
                return;
            }
            if ($this->editingId !== null && (string) AdminCustomField::find($this->editingId)?->type === (string) $value) {
                return;
            }
            $fail(gp247_language_render('validation.in', ['attribute' => gp247_language_render('admin.custom_field.type')]));
        };
    }

    /**
     * Once records hold a value, the field keeps its target and its kind: values of a product
     * field would be lost to every screen after it becomes a customer field, and "red" does not
     * pass the rules of a number.
     *
     * @param string $column type|option
     * @return \Closure Validation closure: fn(string $attribute, mixed $value, \Closure $fail): void
     *
     * @aidlc-unit compat-foundation
     * @aidlc-story US-CMP-custom-field-hardening
     * @aidlc-adr compat-foundation_custom-field-integrity
     */
    protected function keptWhenUsedRule(string $column): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($column): void {
            $field = $this->editingId !== null ? AdminCustomField::find($this->editingId) : null;
            if ($field === null || (string) $field->{$column} === (string) $value) {
                return;
            }
            if (AdminCustomFieldDetail::where('custom_field_id', $field->id)->exists()) {
                $fail(gp247_language_quickly('admin.custom_field.locked_in_use', 'This cannot change: records already hold a value of this field. Create a new field instead.'));
            }
        };
    }

    /**
     * Closure rule enforcing a unique (type, code) pair at the application layer.
     *
     * The code is stored after normalization (gp247_word_format_url), so uniqueness must
     * be checked against the same normalized token — not the raw input — and scoped to the
     * selected type, ignoring the record being edited. This blocks the silent field-collapse
     * caused by keyBy('code') / first() downstream when two definitions share a code.
     * A DB-level unique index is intentionally deferred (existing installs may already hold
     * duplicates; adding the index unguarded would break their update). See ADR/backlog.
     *
     * @return \Closure Validation closure: fn(string $attribute, mixed $value, \Closure $fail): void
     *
     * @aidlc-unit compat-foundation
     * @aidlc-story US-CMP-custom-field-hardening
     * @aidlc-adr ADR-compat-foundation-custom-field-integrity
     */
    protected function uniqueCodePerTypeRule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            $type = (string) ($this->form['type'] ?? '');
            if ($type === '') {
                return; // type rule reports its own error; nothing to scope against yet.
            }

            $normalizedCode = gp247_word_limit(gp247_word_format_url((string) $value), 100);

            $exists = AdminCustomField::where('type', $type)
                ->where('code', $normalizedCode)
                ->when($this->editingId !== null, fn ($query) => $query->where('id', '!=', $this->editingId))
                ->exists();

            if ($exists) {
                $fail(gp247_language_render('admin.custom_field.code_unique_per_type', ['code' => $normalizedCode]));
            }
        };
    }

    /**
     * @param array<string, mixed> $data
     * @return void
     */
    protected function persist(array $data): void
    {
        $attributes = [
            'type' => $data['type'],
            'name' => $data['name'],
            // Normalise the code to a url-safe token, mirroring the brownfield flow.
            'code' => gp247_word_limit(gp247_word_format_url($data['code']), 100),
            'option' => $data['option'] ?? '',
            // WHY: keep the default value raw (not HTML-escaped), as the legacy editor does.
            'default' => (string) ($this->form['default'] ?? ''),
            'required' => empty($data['required']) ? 0 : 1,
            'status' => empty($data['status']) ? 0 : 1,
        ];

        if ($this->editingId !== null) {
            AdminCustomField::where('id', $this->editingId)->update($attributes);

            return;
        }

        AdminCustomField::create($attributes);
    }

    /**
     * Save, then return to the list with a flash.
     *
     * @return void
     */
    public function save(): void
    {
        parent::save();

        session()->flash('gp247_admin_success', gp247_language_render('admin.save_success'));
        $this->redirectRoute('admin_custom_field.index', navigate: true);
    }

    /**
     * @return array{name: string, url: string}
     */
    protected function listCrumb(): array
    {
        return ['name' => gp247_language_render('admin.custom_field.title'), 'url' => route('admin_custom_field.index')];
    }

    /**
     * @return View
     */
    public function render(): View
    {
        return view('gp247-admin::livewire.custom-field-form', [
            'tables' => $this->types(),
        ])->layout('gp247-admin::layouts.admin', [
            'title' => $this->editingId !== null ? 'Edit Custom field' : 'New Custom field',
            'breadcrumb' => $this->listCrumb(),
        ]);
    }
}
