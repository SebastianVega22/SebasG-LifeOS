<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\DebtStrategy;
use App\Http\Controllers\Controller;
use App\Support\SettingsDefaults;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SettingsController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $request->user()->settingsWithDefaults(),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'language' => ['sometimes', Rule::in(['en', 'es', 'pt'])],
            'currency' => ['sometimes', 'string', 'size:3', 'uppercase'],
            'income_cycle' => ['sometimes', 'in:monthly,biweekly,weekly'],
            'paydays' => ['sometimes', 'array', 'max:2'],
            'paydays.*' => ['integer', 'between:1,31'],
            'debt_strategy' => ['sometimes', Rule::in(DebtStrategy::values())],
            'occupation' => ['sometimes', 'nullable', 'string', 'max:255'],
            'pocket_budget' => ['sometimes', 'numeric', 'min:0', 'max:999999999'],
            'extra_income_rule' => ['sometimes', 'array'],
            'extra_income_rule.debt_pct' => ['sometimes', 'integer', 'between:0,100'],
            'extra_income_rule.leisure_pct' => ['sometimes', 'integer', 'between:0,100'],
            'debt_engine' => ['sometimes', 'array'],
            'debt_engine.consolidation_threshold_ea' => ['sometimes', 'numeric', 'between:0,100'],
            'debt_engine.consolidation_rate_ea' => ['sometimes', 'numeric', 'between:0,100'],
            'debt_engine.max_projection_months' => ['sometimes', 'integer', 'between:1,1200'],
            'points_by_level' => ['sometimes', 'array', 'size:4'],
            'points_by_level.*' => ['integer', 'between:0,10000'],
            'grace_window' => ['sometimes', 'array'],
            'grace_window.enabled' => ['sometimes', 'boolean'],
            'grace_window.until' => ['sometimes', 'date_format:H:i'],
            'streak' => ['sometimes', 'array'],
            'streak.days' => ['sometimes', 'integer', 'between:1,365'],
            'streak.min_completion_pct' => ['sometimes', 'integer', 'between:0,100'],
            'streak.multiplier' => ['sometimes', 'numeric', 'between:1,5'],
            'vehicle' => ['sometimes', 'array'],
            'vehicle.default_volume_unit' => ['sometimes', 'in:gal,l'],
            'vehicle.near_km_pct' => ['sometimes', 'numeric', 'between:0,50'],
            'vehicle.near_days' => ['sometimes', 'integer', 'between:0,365'],
            'vehicle.consumption_anomaly_pct' => ['sometimes', 'numeric', 'between:1,100'],
            'vehicle.fuel_types' => ['sometimes', 'array', 'min:1'],
            'vehicle.fuel_types.*' => ['string', 'max:30'],
            'vehicle.fuel_grades' => ['sometimes', 'array', 'min:1'],
            'vehicle.fuel_grades.*' => ['string', 'max:30'],
            'vehicle.maintenance_types' => ['sometimes', 'array', 'min:1'],
            'vehicle.maintenance_types.*' => ['in:preventive,corrective'],
            'vehicle.maintenance_categories' => ['sometimes', 'array', 'min:1'],
            'vehicle.maintenance_categories.*' => ['string', 'max:50'],
            'vehicle.document_types' => ['sometimes', 'array', 'min:1'],
            'vehicle.document_types.*' => ['string', 'max:30'],
            'vehicle.document_warning_days' => ['sometimes', 'array', 'min:1'],
            'vehicle.document_warning_days.*' => ['integer', 'between:0,365'],
            'vehicle.odometer_reminder_days' => ['sometimes', 'integer', 'between:1,90'],
            'vehicle.tire_rotation_km' => ['sometimes', 'integer', 'between:100,200000'],
            'vehicle.tire_actions' => ['sometimes', 'array', 'min:1'],
            'vehicle.tire_actions.*' => ['in:purchase,rotation,alignment,balancing'],
            'vehicle.expense_categories' => ['sometimes', 'array', 'min:1'],
            'vehicle.expense_categories.*' => ['string', 'max:40'],
            'vehicle.checklist_oil_km' => ['sometimes', 'integer', 'between:100,100000'],
            'vehicle.checklist_items' => ['sometimes', 'array', 'min:1'],
            'vehicle.checklist_items.*' => ['string', 'max:120'],
        ]);

        $user = $request->user();
        $current = $user->settingsWithDefaults();
        $settings = SettingsDefaults::merge($current, $data);

        if (array_key_exists('paydays', $data)) {
            $settings['paydays'] = array_values(array_map('intval', $data['paydays']));
        }

        $cycle = (string) ($settings['income_cycle'] ?? 'monthly');

        if ($cycle === 'biweekly') {
            $rawPaydays = is_array($settings['paydays'] ?? null) ? $settings['paydays'] : [];
            $paydays = [];

            foreach ($rawPaydays as $day) {
                $day = (int) $day;
                if ($day >= 1 && $day <= 31 && ! in_array($day, $paydays, true)) {
                    $paydays[] = $day;
                }
            }

            $existingPaydays = is_array($current['paydays'] ?? null) ? $current['paydays'] : [];
            $paydays[0] ??= (int) ($existingPaydays[0] ?? 15);
            $paydays[1] ??= (int) ($existingPaydays[1] ?? 30);
            $settings['paydays'] = array_slice(array_values($paydays), 0, 2);
        } else {
            $settings['paydays'] = [];

            if ($user->recurringPayments()->whereNotNull('paycheck')->exists()) {
                $user->recurringPayments()->whereNotNull('paycheck')->update(['paycheck' => null]);
            }
        }

        $user->forceFill(['settings' => $settings])->save();

        return response()->json([
            'data' => $settings,
        ]);
    }
}
