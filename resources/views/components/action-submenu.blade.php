@props([
    'actions' => [],
    'resultTitle' => '',
])

@php
    $hasActions = ! empty($actions);
    $count = is_countable($actions) ? count($actions) : 0;
@endphp

<div
    x-on:keydown.escape.stop.prevent="returnFocusToInput()"
    x-on:keydown.tab.stop.prevent="moveSubmenuTab($event)"
    x-on:keydown.arrow-down.prevent="moveSubmenu(1)"
    x-on:keydown.arrow-up.prevent="moveSubmenu(-1)"
    role="menu"
    aria-label="{{ __('spotlight::spotlight.actions.for', ['title' => $resultTitle]) }}"
    class="spotlight-submenu bg-primary-50/60 pb-2 pe-4 ps-12 pt-0.5 dark:bg-primary-500/10"
    data-spotlight-submenu
>
    <template x-if="submenuLoading">
        <div aria-hidden="true">
            <x-spotlight::loading-skeleton :rows="1" />
        </div>
    </template>

    @if (! $hasActions)
        <p
            x-show="! submenuLoading"
            class="px-2 py-1.5 text-xs text-gray-600 dark:text-gray-400"
            role="none"
        >
            {{ __('spotlight::spotlight.actions.empty') }}
        </p>
    @else
        <ul
            x-show="! submenuLoading"
            role="none"
            class="flex flex-col gap-1"
            data-spotlight-submenu-items
        >
            @foreach ($actions as $action)
                <li role="none" class="spotlight-submenu-item">
                    {{ $action }}
                </li>
            @endforeach
        </ul>
    @endif

    <span class="sr-only" aria-live="polite">
        {{ __('spotlight::spotlight.actions.announce', ['count' => $count, 'title' => $resultTitle]) }}
    </span>
</div>
