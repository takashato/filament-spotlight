@props([
    'groups' => collect(),
    'activeKey' => null,
])

@php
    /** @var \Illuminate\Support\Collection<string, \Takashato\FilamentSpotlight\DTOs\ResultGroup> $groups */
    $filters = $groups->filter(fn ($group): bool => $group->total > 0);
    $chips = $filters
        ->map(fn ($group): array => ['key' => $group->key, 'text' => $group->label, 'count' => $group->totalLabel()])
        ->prepend(['key' => null, 'text' => __('spotlight::spotlight.filter_all'), 'count' => null]);
@endphp

{{-- One type needs no filter, but an open group always needs the way back. --}}
@if ($filters->count() > 1 || $activeKey !== null)
    <div
        role="group"
        aria-label="{{ __('spotlight::spotlight.filter_label') }}"
        class="spotlight-chips flex flex-none gap-2 overflow-x-auto border-b border-gray-200 px-4 py-2 dark:border-white/10"
    >
        @foreach ($chips as $chip)
            @php($isActive = $chip['key'] === $activeKey)
            <button
                type="button"
                wire:key="spotlight-chip-{{ $chip['key'] ?? 'all' }}"
                data-spotlight-chip
                aria-pressed="{{ $isActive ? 'true' : 'false' }}"
                x-on:click="showGroup(@js($chip['key']))"
                @class([
                    'inline-flex h-[44px] flex-none items-center gap-1.5 whitespace-nowrap rounded-full border px-3.5 text-[14px] transition focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-primary-500 md:h-[32px]',
                    'border-primary-600 bg-primary-50 font-semibold text-primary-700 dark:border-primary-400 dark:bg-primary-500/15 dark:text-primary-300' => $isActive,
                    'border-gray-200 text-gray-700 hover:bg-gray-50 dark:border-white/10 dark:text-gray-200 dark:hover:bg-white/5' => ! $isActive,
                ])
            >
                {{ $chip['text'] }}
                @if ($chip['count'] !== null)
                    <span class="tabular-nums">{{ $chip['count'] }}</span>
                @endif
            </button>
        @endforeach
    </div>
@endif
