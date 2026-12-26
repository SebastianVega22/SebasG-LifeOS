<?php

namespace App\Support;

class SettingsDefaults
{
    /**
     * Default user configuration. Every business value must be configurable,
     * so this is only the starting point stored under users.settings.
     *
     * @return array<string, mixed>
     */
    public static function all(): array
    {
        return [
            'language' => 'en',
            'currency' => 'COP',
            'income_cycle' => 'monthly',
            'paydays' => [],
            'debt_strategy' => 'snowball',
            'occupation' => '',
            'pocket_budget' => 0,
            'extra_income_rule' => [
                'debt_pct' => 80,
                'leisure_pct' => 20,
            ],
            'points_by_level' => [10, 25, 50, 100],
            'debt_engine' => [
                'consolidation_threshold_ea' => 22,
                'consolidation_rate_ea' => 18,
                'max_projection_months' => 600,
            ],
            'grace_window' => [
                'enabled' => true,
                'until' => '10:00',
            ],
            'streak' => [
                'days' => 7,
                'min_completion_pct' => 80,
                'multiplier' => 1.2,
            ],
        ];
    }
}
