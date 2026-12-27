<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Enabled VeyraLife modules
    |--------------------------------------------------------------------------
    |
    | The order here is the default order used for registration and the
    | sequential module guides. User-specific order lives in users.enabled_modules.
    */
    'keys' => ['finance', 'auto', 'calendar'],

    'definitions' => [
        'finance' => [
            'label' => 'Finance',
            'description' => 'Organize accounts, budgets, debts, investments and monthly payments.',
            'guide_path' => '/guia/finanzas',
            'home_path' => '/finance',
        ],
        'auto' => [
            'label' => 'VeyraLife Auto',
            'description' => 'Track fuel, maintenance, legal documents, tires and vehicle alerts.',
            'guide_path' => '/guia/auto',
            'home_path' => '/vehicles',
        ],
        'calendar' => [
            'label' => 'Calendar',
            'description' => 'Plan your ideal week, habits, daily check-ins and rewards.',
            'guide_path' => '/guia/calendario',
            'home_path' => '/schedule',
        ],
    ],
];
