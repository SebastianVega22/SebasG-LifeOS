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
    /**
     * Recursively merges overrides over base settings. Associative maps are
     * merged key by key; lists (e.g. checklist_items) are replaced whole so
     * shorter lists never keep stale trailing defaults.
     *
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function merge(array $base, array $overrides): array
    {
        foreach ($overrides as $key => $value) {
            if (
                array_key_exists($key, $base)
                && is_array($base[$key])
                && is_array($value)
                && ! array_is_list($base[$key])
                && ! array_is_list($value)
            ) {
                $base[$key] = self::merge($base[$key], $value);
            } else {
                $base[$key] = $value;
            }
        }

        return $base;
    }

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
            'vehicle' => [
                'default_volume_unit' => 'gal',
                'near_km_pct' => 10,
                'near_days' => 30,
                'consumption_anomaly_pct' => 20,
                'fuel_types' => ['gasoline', 'diesel', 'hybrid', 'gas', 'electric'],
                'fuel_grades' => ['corriente', 'extra', 'diesel'],
                'maintenance_types' => ['preventive', 'corrective'],
                'maintenance_categories' => [
                    'oil_filters',
                    'brakes',
                    'suspension',
                    'timing_belt',
                    'tires',
                    'electrical',
                    'bodywork',
                    'other',
                ],
                'document_types' => ['soat', 'rtm', 'tax', 'insurance', 'extinguisher'],
                'document_warning_days' => [30, 15, 7],
                'odometer_reminder_days' => 15,
                'tire_rotation_km' => 10000,
                'tire_actions' => ['purchase', 'rotation', 'alignment', 'balancing'],
                'expense_categories' => [
                    'tolls',
                    'parking',
                    'car_wash',
                    'accessories',
                    'fines',
                    'insurance',
                    'tax',
                    'other',
                ],
                'checklist_oil_km' => 5000,
                'checklist_items' => [
                    'Refrigerante',
                    'Luces',
                    'Limpiaparabrisas',
                    'Presión de llantas (incluido repuesto)',
                    'Estado físico del kit de carretera',
                ],
            ],
        ];
    }
}
