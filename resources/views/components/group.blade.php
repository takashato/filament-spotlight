@props([
    'group' => null,
    'isSearching' => false,
    'isOpen' => false,
    'highlightedId' => null,
    'actionsForFocused' => [],
])

@php
    /** @var \Takashato\FilamentSpotlight\DTOs\ResultGroup $group */
    $shown = $group->results->count();
    $hasMore = $shown < $group->total;
@endphp

<div {{ $attributes->class('spotlight-group') }} role="group" aria-label="{{ $group->label }}">
    <div
        class="sticky top-0 z-10 flex items-center justify-between gap-4 bg-white px-4 pb-1 pt-3 text-[13px] font-semibold text-gray-600 dark:bg-gray-900 dark:text-gray-400"
        aria-hidden="true"
    >
        <span class="truncate">{{ $group->label }}</span>
        @if ($isSearching && ! $group->failed)
            <span class="flex-none tabular-nums">
                {{ $hasMore || $group->totalIsCapped ? $shown.' / '.$group->totalLabel() : $group->total }}
            </span>
        @endif
    </div>

    @if ($group->failed)
        <p data-spotlight-failed class="px-4 py-2 text-[14px] text-gray-600 dark:text-gray-400">
            {{ __('spotlight::spotlight.group_failed', ['label' => $group->label]) }}
        </p>
    @endif

    {{-- ARIA INVARIANT: rows render as role="option" inside the group; the parent --}}
    {{-- listbox lives in palette.blade.php. <ul role="presentation"> keeps the --}}
    {{-- listbox flat from an a11y tree perspective. --}}
    <ul role="presentation" class="pb-1">
        @foreach ($group->results as $result)
            @php($isHighlighted = $highlightedId === $result->sourceKey().'::'.$result->id())
            <x-spotlight::result
                :result="$result"
                :is-highlighted="$isHighlighted"
                :actions="$isHighlighted ? $actionsForFocused : []"
            />
        @endforeach
    </ul>

    @if ($hasMore && ! $isOpen)
        <button
            type="button"
            x-on:click="viewAll(@js($group->key))"
            class="flex min-h-[44px] w-full items-center pe-4 ps-12 text-start text-[14px] font-semibold text-primary-700 hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-primary-500 md:min-h-[36px] dark:text-primary-400 dark:hover:bg-white/5"
        >
            {{ __('spotlight::spotlight.view_all', ['count' => $group->totalLabel(), 'label' => $group->label]) }}
        </button>
    @endif
</div>
