@props([
    'result' => null,
    'isHighlighted' => false,
    'actions' => [],
])

@php
    if (! $result) { return; }
    $directive = $result->handler();
    $payload = method_exists($result, 'payload') ? $result->payload() : [];
    $rowKey = $result->sourceKey().'::'.$result->id();
    $rowId = 'spotlight-result-'.$result->sourceKey().'-'.$result->id();
    $rowTitleId = $rowId.'-title';
    $hasActions = (bool) ($payload['has_actions'] ?? false);
    $secondary = implode(' · ', array_filter([$result->subtitle(), $result->badge()], filled(...)));
    $plainTitle = html_entity_decode(strip_tags($result->title()), ENT_QUOTES | ENT_HTML5, 'UTF-8');
@endphp

{{-- ARIA INVARIANT: an option cannot contain a control, so the actions button is --}}
{{-- a sibling of the role="option" element, not a child. --}}
<li
    role="presentation"
    wire:key="spotlight-row-{{ $rowKey }}"
    class="spotlight-result group flex items-center text-sm transition"
    :class="highlightedId === @js($rowKey)
        ? 'spotlight-result-active bg-primary-50 text-primary-900 dark:bg-primary-500/15 dark:text-white'
        : 'text-gray-900 hover:bg-gray-50 dark:text-gray-100 dark:hover:bg-white/5'"
    x-on:mousemove="highlightFromPointer(@js($rowKey))"
>
    <div
        id="{{ $rowId }}"
        role="option"
        data-spotlight-row="{{ $rowKey }}"
        data-spotlight-has-actions="{{ $hasActions ? '1' : '0' }}"
        @if ($hasActions) data-spotlight-payload="{{ json_encode($payload, JSON_THROW_ON_ERROR) }}" @endif
        :aria-selected="highlightedId === @js($rowKey) ? 'true' : 'false'"
        class="flex min-h-[56px] min-w-0 flex-1 cursor-pointer items-center gap-3 py-2 pe-2 ps-4 md:min-h-[44px]"
        x-on:click="dispatchResult(@js([
            'sourceKey' => $result->sourceKey(),
            'resultId'  => $result->id(),
            'title'     => $result->title(),
            'directive' => $directive,
            'payload'   => $payload,
        ]))"
    >
        @if ($result->icon())
            <x-filament::icon :icon="$result->icon()" class="h-5 w-5 flex-none text-gray-400 dark:text-gray-500" aria-hidden="true" />
        @else
            <span class="h-5 w-5 flex-none"></span>
        @endif

        <div class="min-w-0 flex-1 md:flex md:items-center md:gap-4">
            <span id="{{ $rowTitleId }}" class="line-clamp-2 text-[15px] leading-snug [overflow-wrap:anywhere] md:line-clamp-1 md:flex-1 md:text-[14px]">
                {{-- SECURITY: the title is the ONLY field rendered as raw HTML. --}}
                {{-- MatchHighlighter escapes the source title and wraps matches in --}}
                {{-- <mark>. Anything that skips it and lands here is an XSS hole. --}}
                {!! $result->title() !!}
            </span>
            @if ($secondary !== '')
                <span class="block truncate text-[13px] text-gray-600 md:max-w-[45%] md:flex-none dark:text-gray-400">{{ $secondary }}</span>
            @endif
        </div>
    </div>

    @if ($hasActions)
        <button
            type="button"
            x-on:click="toggleActions(@js($rowKey))"
            aria-label="{{ __('spotlight::spotlight.actions.for', ['title' => $plainTitle]) }}"
            :aria-expanded="openSubmenuFor === @js($rowKey) ? 'true' : 'false'"
            :aria-busy="submenuLoading && openSubmenuFor === @js($rowKey) ? 'true' : 'false'"
            class="me-1 inline-flex h-[44px] w-[44px] flex-none items-center justify-center rounded-lg text-gray-500 hover:bg-gray-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-primary-500 aria-busy:animate-pulse md:h-[36px] md:w-[36px] dark:text-gray-400 dark:hover:bg-white/10"
        >
            <x-filament::icon icon="heroicon-m-ellipsis-horizontal" class="h-5 w-5" aria-hidden="true" />
        </button>
    @endif
</li>

{{-- Actions sit right below their row. Alpine hides them; the server only adds them. --}}
@if ($isHighlighted && $hasActions)
    <li
        role="presentation"
        wire:key="spotlight-submenu-{{ $rowKey }}"
        data-spotlight-submenu-row="{{ $rowKey }}"
        x-show="openSubmenuFor === @js($rowKey)"
    >
        <x-spotlight::action-submenu
            :actions="$actions"
            :result-title="$plainTitle"
        />
    </li>
@endif
