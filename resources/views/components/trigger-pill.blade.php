@props([
    'shortcut' => null,
])

{{-- Widths live in spotlight.css: an icon below 340px, a field that fills the --}}
{{-- topbar below 640px, and a fixed-width field above. --}}
<button
    type="button"
    x-data="spotlightTrigger"
    x-on:click.prevent="$dispatch('spotlight-open')"
    class="spotlight-trigger items-center gap-2 border border-transparent text-start text-[14px] text-gray-600 transition hover:border-primary-600 hover:text-gray-900 focus:outline-none active:bg-primary-50 dark:text-gray-400 dark:hover:border-primary-400 dark:hover:text-white dark:active:bg-primary-500/15"
    aria-keyshortcuts="{{ $shortcut ?? config('spotlight.shortcut.keys', 'mod+k') }}"
    aria-label="{{ __('spotlight::spotlight.trigger_label') }}"
>
    <x-filament::icon icon="heroicon-o-magnifying-glass" class="h-5 w-5 flex-none" aria-hidden="true" />
    <span class="spotlight-trigger-text min-w-0 flex-1 truncate">
        <span class="sm:hidden">{{ __('spotlight::spotlight.trigger_text_short') }}</span>
        <span class="hidden sm:inline lg:hidden">{{ __('spotlight::spotlight.trigger_text_medium') }}</span>
        <span class="hidden lg:inline">{{ __('spotlight::spotlight.trigger_text') }}</span>
    </span>
    <kbd
        x-cloak
        x-text="shortcutLabel"
        class="hidden flex-none rounded border border-gray-200 bg-white px-1.5 py-0.5 font-sans text-xs text-gray-600 sm:block dark:border-white/10 dark:bg-white/5 dark:text-gray-400"
    ></kbd>
</button>
