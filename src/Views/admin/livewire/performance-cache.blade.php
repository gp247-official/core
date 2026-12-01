{{--
    "Performance & cache" screen (ADR admin-shell_performance-cache-screen): cache store status,
    cache buttons from CacheActionRegistry, when to move to Redis, and the lookup-list cache
    settings (CacheConfigForm, embedded). Only classes already used in the built admin.css.

    @aidlc-unit admin-shell
    @aidlc-story US-AUI-performance-cache-screen, US-AUI-cache-config-hardening
    @aidlc-adr admin-shell_performance-cache-screen

    Variables:
      - $status       (array{driver: string, alert: ?AdminAlert, config_cached: bool, routes_cached: bool})
      - $actions      (array<string, array{label, hint, class, sort}>)
      - $lookupEffect (string) one line: what the lookup-list cache gains on this driver
      - $docUrl       (string) help page of the cache system
--}}
@php
    $alert = $status['alert'];
    $level = $alert?->level ?? 'unknown';
    $alertType = match ($level) {
        'critical' => 'error',
        'warning' => 'warning',
        'ok' => 'success',
        default => 'info',
    };
@endphp
<div class="max-w-3xl space-y-5">

    {{-- Status --}}
    <x-gp247::card data-testid="admin-shell-cache-status" data-level="{{ $level }}">
        <x-slot:header>
            <h3 class="text-base font-semibold text-gray-800 dark:text-gray-100">
                <i class="fas fa-heartbeat mr-1.5 text-gray-400"></i>{{ gp247_language_render('admin.cache.status_title') }}
            </h3>
        </x-slot:header>
        <x-gp247::alert :type="$alertType">
            @if ($alert)
                <div>
                    <p class="font-medium">{{ $alert->message }}</p>
                    @if ($alert->detail !== '')
                        <p class="mt-1 font-mono text-xs">{{ $alert->detail }}</p>
                    @endif
                </div>
            @else
                {{ gp247_language_render('admin.cache.status_check_failed') }}
            @endif
        </x-gp247::alert>
        <table class="mt-3 w-full text-sm">
            <tbody class="divide-y divide-gray-100 dark:divide-gray-700/50">
                <tr>
                    <td class="py-2.5 pr-4 text-gray-600 dark:text-gray-300">{{ gp247_language_render('admin.cache.status_driver') }}</td>
                    <td class="py-2.5 text-right"><x-gp247::badge color="blue"><span data-testid="admin-shell-cache-driver">{{ $status['driver'] }}</span></x-gp247::badge></td>
                </tr>
                <tr>
                    <td class="py-2.5 pr-4 text-gray-600 dark:text-gray-300">{{ gp247_language_render('admin.cache.status_config_cache') }}</td>
                    <td class="py-2.5 text-right">
                        <x-gp247::badge :color="$status['config_cached'] ? 'green' : 'gray'">{{ gp247_language_render($status['config_cached'] ? 'admin.cache.status_on' : 'admin.cache.status_off') }}</x-gp247::badge>
                    </td>
                </tr>
                <tr>
                    <td class="py-2.5 pr-4 text-gray-600 dark:text-gray-300">{{ gp247_language_render('admin.cache.status_route_cache') }}</td>
                    <td class="py-2.5 text-right">
                        <x-gp247::badge :color="$status['routes_cached'] ? 'green' : 'gray'">{{ gp247_language_render($status['routes_cached'] ? 'admin.cache.status_on' : 'admin.cache.status_off') }}</x-gp247::badge>
                    </td>
                </tr>
            </tbody>
        </table>
    </x-gp247::card>

    {{-- Buttons (CacheActionRegistry; packages and plugins add their own) --}}
    <x-gp247::card>
        <x-slot:header>
            <h3 class="text-base font-semibold text-gray-800 dark:text-gray-100">
                <i class="fas fa-broom mr-1.5 text-gray-400"></i>{{ gp247_language_render('admin.cache.actions_title') }}
            </h3>
        </x-slot:header>
        <table class="w-full text-sm">
            <tbody class="divide-y divide-gray-100 dark:divide-gray-700/50">
                @foreach ($actions as $key => $action)
                    <tr wire:key="cache-action-{{ $key }}">
                        <td class="py-2.5 pr-4">
                            <p class="font-medium text-gray-700 dark:text-gray-200">{{ gp247_language_render($action['label']) }}</p>
                            @if ($action['hint'] !== '')
                                <p class="text-xs text-gray-500 dark:text-gray-400">{{ gp247_language_render($action['hint']) }}</p>
                            @endif
                        </td>
                        <td class="py-2.5 text-right">
                            <x-gp247::button type="button" size="sm" variant="secondary" class="whitespace-nowrap"
                                wire:click="runAction('{{ $key }}')"
                                wire:confirm="{{ gp247_language_render('admin.cache.action_confirm') }}"
                                wire:loading.attr="disabled"
                                data-testid="admin-shell-cache-action-{{ $key }}">
                                {{ gp247_language_render('admin.cache.action_run') }}
                            </x-gp247::button>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </x-gp247::card>

    {{-- When to move to Redis / Memcached --}}
    <x-gp247::card>
        <x-slot:header>
            <h3 class="text-base font-semibold text-gray-800 dark:text-gray-100">
                <i class="fas fa-lightbulb mr-1.5 text-gray-400"></i>{{ gp247_language_render('admin.cache.guide_title') }}
            </h3>
        </x-slot:header>
        <p class="text-sm text-gray-600 dark:text-gray-300">{{ gp247_language_render('admin.cache.guide_text') }}</p>
        <p class="mt-2 text-sm">
            <a href="{{ $docUrl }}" target="_blank" rel="noopener noreferrer" class="text-blue-600 hover:underline dark:text-blue-400">
                <i class="fas fa-book"></i> {{ gp247_language_render('admin.cache.guide_link') }}
            </a>
        </p>
    </x-gp247::card>

    {{-- Lookup-list cache settings --}}
    <x-gp247::card data-testid="admin-shell-cache-lookup">
        <x-slot:header>
            <h3 class="text-base font-semibold text-gray-800 dark:text-gray-100">
                <i class="fas fa-list mr-1.5 text-gray-400"></i>{{ gp247_language_render('admin.cache.lookup_title') }}
            </h3>
        </x-slot:header>
        <p class="mb-3 text-xs text-gray-500 dark:text-gray-400">{{ $lookupEffect }}</p>
        @livewire(\GP247\Core\AdminShell\Http\Livewire\CacheConfigForm::class, key('cache-config-form'))
    </x-gp247::card>
</div>
