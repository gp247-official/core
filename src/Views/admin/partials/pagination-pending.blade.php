{{--
    TailAdmin pagination for a list whose total is not known yet (US-UI-002): the page range, "counting…" in place of
    the total, previous / next from the rows fetched (a simple paginator reads one row more than the page), and a
    `wire:init` call to the screen's count action, which re-renders the list with the full pagination once it knows
    the total. Same look as partials/pagination.

    @aidlc-unit admin-shell
    @aidlc-story US-UI-002

    Variables (provided by $paginator->links($view, $data)):
      - $paginator (Illuminate\Contracts\Pagination\Paginator): the current page.
      - $countAction (string): Livewire action that counts the total (letters, digits, underscore).
--}}
@php
    $countAction = preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', (string) ($countAction ?? '')) === 1 ? $countAction : null;
@endphp
@if ($paginator->hasPages())
    <nav class="flex items-center justify-between text-sm" role="navigation">
        <p class="text-gray-500 dark:text-gray-400">
            {{ $paginator->firstItem() }}–{{ $paginator->lastItem() }} /
            <span data-testid="admin-pagination-counting" @if ($countAction) wire:init="{{ $countAction }}" @endif>{{ gp247_language_render('admin.pagination.counting') }}</span>
        </p>

        <div class="flex items-center gap-1">
            <button type="button" wire:click="previousPage" wire:loading.attr="disabled"
                @disabled($paginator->onFirstPage())
                class="rounded-lg border border-gray-300 px-3 py-1.5 transition hover:bg-gray-100 disabled:opacity-40 dark:border-gray-600 dark:hover:bg-gray-700">
                <i class="fas fa-angle-left"></i>
            </button>

            <span class="px-2 text-gray-600 dark:text-gray-300">
                {{ $paginator->currentPage() }} / …
            </span>

            <button type="button" wire:click="nextPage" wire:loading.attr="disabled"
                @disabled(! $paginator->hasMorePages())
                class="rounded-lg border border-gray-300 px-3 py-1.5 transition hover:bg-gray-100 disabled:opacity-40 dark:border-gray-600 dark:hover:bg-gray-700">
                <i class="fas fa-angle-right"></i>
            </button>
        </div>
    </nav>
@endif
