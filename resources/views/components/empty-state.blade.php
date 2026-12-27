@props([
    'query' => '',
])

<div class="px-7 py-12 text-center text-sm text-gray-600 dark:text-gray-400">
    @if (trim($query) === '')
        <p>{{ __('spotlight::spotlight.empty_no_query') }}</p>
    @else
        <p class="mb-1 text-base font-semibold text-gray-900 [overflow-wrap:anywhere] dark:text-white">
            {{ __('spotlight::spotlight.empty_no_results', ['query' => $query]) }}
        </p>
        <p>{{ __('spotlight::spotlight.empty_hint') }}</p>
    @endif
</div>
