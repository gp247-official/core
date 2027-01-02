{{--
    Single config input bound (deferred) to values.<key> (ADR-005, amended 2026-09-05):
    a checkbox (bool), number, select, password or text input. Edits stay in the buffer;
    the component's save() writes them all on Submit — nothing persists on change.

    @aidlc-unit admin-shell-rbac
    @aidlc-story US-UI-005
    @aidlc-adr ADR-005

    Variables: $key (string), $type (bool|number|select|password|text), $options (array, for "select"),
      $placeholder (string, optional — hint text for number/password/text inputs; default ''),
      $switch (array|null, optional — ConfigForm::modeSwitches() entry: draws a bool as a two-sided switch),
      $switchPending (bool, optional — the switch differs from the saved value).
--}}
@if ($type === 'bool' && !empty($switch))
    {{-- Two named modes side by side; the coloured thumb slides to the chosen one. Changing it only
         updates the form buffer (re-rendering the blocks below) — save() still does the writing.
         Thumb geometry is inline: those utilities are not in the prebuilt admin.css (gp247.md §3a). --}}
    @php
        $switchOn = (bool) ($this->values[$key] ?? false);
        $switchTone = ($switch[$switchOn ? 'on' : 'off']['tone'] ?? '');
        $switchThumb = ['warning' => 'bg-amber-500', 'success' => 'bg-green-700'][$switchTone] ?? 'bg-blue-600';
        $switchText = $switchTone === 'warning' ? 'text-gray-900' : 'text-white';
    @endphp
    <div role="group" aria-label="{{ $switch['label'] ?? '' }}" data-testid="config-form-switch-{{ $key }}"
        class="relative grid w-full grid-cols-2 rounded-lg border border-gray-200 bg-gray-100 p-1 dark:border-gray-600 dark:bg-gray-700" style="min-width:14rem">
        <span aria-hidden="true" class="absolute rounded-md shadow transition-all {{ $switchThumb }}"
            style="top:0.25rem;bottom:0.25rem;width:calc(50% - 0.25rem);inset-inline-start:{{ $switchOn ? '0.25rem' : '50%' }}"></span>
        @foreach (['on' => true, 'off' => false] as $side => $state)
            <button type="button" wire:click="$set('values.{{ $key }}', {{ $state ? 'true' : 'false' }})"
                aria-pressed="{{ $switchOn === $state ? 'true' : 'false' }}" data-testid="config-form-switch-{{ $key }}-{{ $side }}"
                class="relative z-10 inline-flex items-center justify-center gap-2 rounded-md px-3 py-1.5 text-sm transition-colors focus:outline-none focus:ring-2 focus:ring-blue-500 {{ $switchOn === $state ? 'font-semibold ' . $switchText : 'font-medium text-gray-500 hover:text-gray-700 dark:text-gray-300' }}">
                @if ($switchOn === $state)
                    <i class="fas fa-check-circle" aria-hidden="true"></i>
                @endif
                {{ $switch[$side]['label'] ?? '' }}
            </button>
        @endforeach
    </div>
    @if (!empty($switchPending) && !empty($switch['pending']))
        <p data-testid="config-form-switch-pending-{{ $key }}" role="status" class="mt-2 text-xs font-medium text-amber-700 dark:text-amber-300">
            <i class="fas fa-exclamation-triangle" aria-hidden="true"></i> {{ $switch['pending'] }}
        </p>
    @endif
@elseif ($type === 'toggle')
    {{-- On/off switch (same boolean binding as a checkbox, styled as a slider).
         The knob is a real element (not an ::after pseudo) so it relies only on
         standard utilities the build is known to emit. --}}
    <label class="relative inline-flex h-6 w-11 cursor-pointer items-center">
        <input type="checkbox" wire:model="values.{{ $key }}" class="peer sr-only">
        <span class="absolute inset-0 rounded-full bg-gray-200 transition-colors peer-checked:bg-blue-600 peer-focus:ring-2 peer-focus:ring-blue-500 dark:bg-gray-600"></span>
        <span class="absolute left-0.5 h-5 w-5 rounded-full bg-white shadow transition-transform peer-checked:translate-x-5"></span>
    </label>
@elseif ($type === 'bool')
    <x-gp247::checkbox wire:model="values.{{ $key }}" />
@elseif ($type === 'number')
    <input type="number" wire:model="values.{{ $key }}" placeholder="{{ $placeholder ?? '' }}"
        class="w-28 rounded-lg border border-gray-300 px-2 py-1 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100">
@elseif ($type === 'select')
    <select wire:model="values.{{ $key }}"
        class="w-full rounded-lg border border-gray-300 px-2 py-1 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100">
        @foreach ($options ?? [] as $value => $label)
            <option value="{{ $value }}">{{ $label }}</option>
        @endforeach
    </select>
@elseif ($type === 'password')
    {{-- WHY: secrets (e.g. smtp_password) must not render as readable text
         (NFR-SEC-mail-secret-display). autocomplete off avoids the browser
         offering the admin's own saved passwords. --}}
    <input type="password" autocomplete="new-password" wire:model="values.{{ $key }}" placeholder="{{ $placeholder ?? '' }}"
        class="w-full rounded-lg border border-gray-300 px-2 py-1 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100">
@else
    <input type="text" wire:model="values.{{ $key }}" placeholder="{{ $placeholder ?? '' }}"
        class="w-full rounded-lg border border-gray-300 px-2 py-1 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100">
@endif
