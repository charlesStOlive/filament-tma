<?php

// La page « Ma journée » du Support (`Filament\Pages\MyDay`).
return [
    'navigation' => 'Ma journée',
    'title' => 'Ma journée',
    'description' => 'Les tickets et les tâches ouverts ce jour-là (clos ou terminés le jour même compris), et ceux où vous avez saisi du temps.',
    'help' => 'Ma journée',
    'columns' => [
        'item' => 'Ticket ou tâche',
        'day' => 'Ce jour',
        'total' => 'Total',
    ],
    'filters' => [
        'instance' => 'Application',
        'all_instances' => 'Toutes',
    ],
    'tma' => 'TMA',
    'previous' => 'Jour précédent',
    'next' => 'Jour suivant',
    'today' => 'Aujourd’hui',
    'pick' => 'Choisir un jour',
    'day' => 'Jour',
    'show' => 'Afficher',
    'log' => 'Temps',
    'log_heading' => 'Saisir du temps · :item',
    'logged' => ':time sur :item',
    'hide' => 'Masquer',
    'hide_help' => 'Masquer cette ligne pour la session',
    'unhide' => 'Réafficher',
    'hidden_row' => 'Masquée pour la session',
    'show_hidden' => '{1} 1 masquée|[2,*] :n masquées',
    'hide_hidden' => 'Cacher les masquées',
    'day_total' => 'Total du jour',
    'totals_line' => 'Total du jour : :day · :month_label : :month',
    'empty' => 'Rien d’ouvert ce jour-là',
];
