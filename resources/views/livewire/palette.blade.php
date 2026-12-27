{{-- SECURITY: result fields render via {{ }} (escaped). MatchHighlighter output --}}
{{-- is the only pre-escaped HTML and uses {!! !!} deliberately. --}}
{{-- ARIA INVARIANTS (WCAG 2.1 AA combobox pattern): --}}
{{--   - Search input: role=combobox, aria-controls -> #spotlight-listbox --}}
{{--   - Result wrapper: role=listbox, id=spotlight-listbox --}}
{{--   - Live region: role=status aria-live=polite, sr-only --}}
<div
    x-data="spotlight"
    x-on:keydown.window.escape="handleEscape()"
    x-on:spotlight-open.window="open()"
    x-on:spotlight-close.window="close()"
    x-on:spotlight:dispatch.window="dispatch($event.detail.directive)"
    wire:ignore.self
    class="spotlight-root"
>
    <template x-teleport="body">
        <div
            x-ref="overlay"
            x-show="isOpen"
            x-cloak
            class="spotlight-overlay fixed inset-0 z-[9999] flex items-start justify-center bg-gray-950/40 backdrop-blur-sm md:px-4 md:pt-[12vh]"
            x-transition.opacity
            x-on:click.self="close()"
            role="presentation"
        >
            <div
                x-ref="modal"
                x-trap.inert.noscroll="isOpen"
                x-on:keydown.tab="trapTab($event)"
                role="dialog"
                aria-modal="true"
                aria-label="{{ __('spotlight::spotlight.trigger_label') }}"
                class="spotlight-modal flex w-full flex-col overflow-hidden bg-white md:max-w-[680px] md:rounded-xl shadow-2xl ring-1 ring-gray-200 dark:bg-gray-900 dark:ring-white/10"
                x-transition:enter="transition ease-out duration-200"
                x-transition:enter-start="opacity-0 -translate-y-2"
                x-transition:enter-end="opacity-100 translate-y-0"
            >
                {{-- ARIA live region: announces result counts + open/close transitions to screen readers. --}}
                <div
                    role="status"
                    aria-live="polite"
                    aria-atomic="true"
                    class="sr-only"
                    x-text="resultsAnnouncement"
                ></div>

                <div class="flex flex-none items-center gap-1 border-b border-gray-200 py-1 pe-1 ps-4 md:pe-4 dark:border-white/10">
                    <x-filament::icon
                        icon="heroicon-o-magnifying-glass"
                        class="h-5 w-5 flex-none text-gray-400 dark:text-gray-500"
                        aria-hidden="true"
                    />
                    <input
                        x-ref="input"
                        type="search"
                        autocomplete="off"
                        spellcheck="false"
                        enterkeyhint="go"
                        wire:model.live.debounce.{{ (int) config('spotlight.debounce_ms', 200) }}ms="query"
                        x-on:input="onQueryInput()"
                        x-on:keydown="handleListKey($event)"
                        placeholder="{{ __('spotlight::spotlight.search_placeholder') }}"
                        role="combobox"
                        aria-expanded="true"
                        aria-controls="spotlight-listbox"
                        aria-autocomplete="list"
                        aria-label="{{ __('spotlight::spotlight.search_placeholder') }}"
                        :aria-activedescendant="highlightedRowDomId"
                        class="spotlight-input h-[44px] min-w-0 flex-1 border-0 bg-transparent px-2 text-base text-gray-900 placeholder-gray-500 focus:border-0 focus:outline-none focus:ring-0 dark:text-white dark:placeholder-gray-400"
                    />
                    {{-- Hidden through CSS while the input is empty. --}}
                    <button
                        type="button"
                        x-on:click="clearQuery()"
                        class="spotlight-clear inline-flex h-[44px] w-[44px] flex-none items-center justify-center rounded-lg text-gray-500 hover:bg-gray-100 hover:text-gray-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-primary-500 dark:text-gray-400 dark:hover:bg-white/5 dark:hover:text-gray-200"
                        aria-label="{{ __('spotlight::spotlight.clear_label') }}"
                    >
                        <x-filament::icon icon="heroicon-o-x-mark" class="h-5 w-5" aria-hidden="true" />
                    </button>
                    <button
                        type="button"
                        x-on:click="close()"
                        class="spotlight-close inline-flex h-[44px] min-w-[44px] flex-none items-center justify-center rounded-lg px-3 text-base font-semibold text-primary-700 active:bg-gray-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-primary-500 md:hidden dark:text-primary-400 dark:active:bg-white/5"
                    >
                        {{ __('spotlight::spotlight.close') }}
                    </button>
                    <kbd class="hidden flex-none text-xs font-medium md:block">Esc</kbd>
                </div>

                @php
                    $groups = $this->groups;
                    $actionsForFocused = $this->actionsForFocused;
                    $isSearching = trim($query) !== '';
                    // An unknown key shows every group, as in the engine.
                    $openGroup = $activeGroup !== null ? $groups->get($activeGroup) : null;
                    $visibleGroups = $openGroup ? collect([$openGroup]) : $groups;
                @endphp

                @if ($isSearching)
                    <x-spotlight::group-chips :groups="$groups" :active-key="$openGroup?->key" />
                @endif

                {{-- ARIA: role=listbox; option rows live inside <x-spotlight::group>. --}}
                <div
                    x-ref="list"
                    id="spotlight-listbox"
                    role="listbox"
                    tabindex="-1"
                    aria-label="{{ __('spotlight::spotlight.search_placeholder') }}"
                    data-spotlight-query="{{ $query }}"
                    data-spotlight-group="{{ $activeGroup }}"
                    class="spotlight-results min-h-0 flex-1 overflow-y-auto overscroll-contain focus:outline-none md:max-h-[60vh]"
                    wire:loading.class="opacity-60"
                    wire:target="query, activeGroup"
                >
                    <div wire:loading.delay wire:target="query" class="w-full" aria-hidden="true">
                        <x-spotlight::loading-skeleton />
                    </div>

                    <div wire:loading.delay.remove wire:target="query">
                        @forelse ($visibleGroups as $group)
                            <x-spotlight::group
                                wire:key="spotlight-group-{{ $group->key }}"
                                :group="$group"
                                :is-searching="$isSearching"
                                :is-open="$group === $openGroup"
                                :highlighted-id="$highlightedId"
                                :actions-for-focused="$actionsForFocused"
                            />
                        @empty
                            <x-spotlight::empty-state :query="$query" />
                        @endforelse
                    </div>
                </div>

                <div class="hidden flex-none items-center justify-between gap-4 border-t border-gray-200 bg-gray-50 px-4 py-2 text-xs text-gray-600 md:flex dark:border-white/10 dark:bg-gray-950/50 dark:text-gray-400">
                    <div class="flex items-center gap-3">
                        <span><kbd>↑↓</kbd> {{ __('spotlight::spotlight.footer_navigate') }}</span>
                        <span><kbd>↵</kbd> {{ __('spotlight::spotlight.footer_open') }}</span>
                        <span><kbd>Tab</kbd> {{ __('spotlight::spotlight.footer_actions') }}</span>
                    </div>
                    <span><kbd>Esc</kbd> {{ __('spotlight::spotlight.footer_close') }}</span>
                </div>
            </div>
        </div>
    </template>

    {{-- Filament action lifecycle: modals/forms/confirm dialogs render here. --}}
    {{-- Placed outside the teleported overlay so the action modal can stack on --}}
    {{-- top of the palette without fighting its x-trap focus boundary. --}}
    <x-filament-actions::modals />
</div>
