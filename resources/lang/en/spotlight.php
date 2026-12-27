<?php

declare(strict_types=1);

return [
    // Trigger pill + input chrome.
    'trigger_label' => 'Open search palette',
    'search_placeholder' => 'Search anything…',

    // Trigger text by width: from 1024px, from 640px, and below.
    'trigger_text' => 'Search anything…',
    'trigger_text_medium' => 'Search…',
    'trigger_text_short' => 'Search',

    // Footer hint chips.
    'footer_navigate' => 'navigate',
    'footer_open' => 'open',
    'footer_actions' => 'actions',
    'footer_close' => 'close',
    'close' => 'Close',
    'clear_label' => 'Clear search',

    // Result groups.
    'filter_label' => 'Filter by type',
    'filter_all' => 'All',
    'view_all' => 'View all :count :label',
    'group_failed' => 'Could not search :label right now.',

    // Empty / error states.
    'empty_no_query' => 'Start typing to search.',
    'empty_no_results' => 'No results for ":query"',
    'empty_hint' => 'Check the code, or try a name.',

    // Surfaced when a server-validated dispatch is rejected (defense-in-depth).
    'dispatch_invalid' => 'That action is not available.',
    'dispatch_failed' => 'Something went wrong opening that result.',

    // Per-row Filament actions submenu (Tab to open).
    'actions' => [
        'label' => 'Actions',
        'for' => 'Actions for :title',
        'loading' => 'Loading actions…',
        'empty' => 'No actions available.',
        'error' => 'Could not load actions for this row.',
        'announce' => ':count actions for :title',
    ],
];
