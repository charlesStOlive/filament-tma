<?php

// The Support "My day" page (`Filament\Pages\MyDay`).
return [
    'navigation' => 'My day',
    'title' => 'My day',
    'description' => 'Tickets and tasks open on that day (including those closed or completed that day), and those you logged time on.',
    'help' => 'My day',
    'columns' => [
        'item' => 'Ticket or task',
        'day' => 'This day',
        'total' => 'Total',
    ],
    'filters' => [
        'instance' => 'Application',
        'all_instances' => 'All',
    ],
    'tma' => 'TMA',
    'previous' => 'Previous day',
    'next' => 'Next day',
    'today' => 'Today',
    'pick' => 'Pick a day',
    'day' => 'Day',
    'show' => 'Show',
    'log' => 'Time',
    'log_heading' => 'Log time · :item',
    'logged' => ':time on :item',
    'hide' => 'Hide',
    'hide_help' => 'Hide this row for the session',
    'unhide' => 'Show again',
    'hidden_row' => 'Hidden for the session',
    'show_hidden' => '{1} 1 hidden|[2,*] :n hidden',
    'hide_hidden' => 'Hide hidden rows',
    'day_total' => 'Day total',
    'totals_line' => 'Day total: :day · :month_label: :month',
    'empty' => 'Nothing open that day',
];
