<?php

namespace App\Services;

use App\Models\DailyTask;
use App\Models\Debt;
use App\Models\User;

/**
 * Closing protocol from the spec: when a product marked for cancellation
 * reaches zero, the calendar receives a priority task to cancel it.
 */
final class DebtSettlementService
{
    public function registerCloseProtocol(User $user, Debt $debt): ?DailyTask
    {
        if ($debt->keep_after_payoff) {
            return null;
        }

        $pillar = $user->lifePillars()
            ->where('name', 'like', '%Financ%')
            ->orderBy('id')
            ->first()
            ?? $user->lifePillars()->orderBy('id')->first();

        if ($pillar === null) {
            return null;
        }

        $settings = $user->settingsWithDefaults();

        return $user->dailyTasks()->firstOrCreate(
            [
                'task_date' => now()->toDateString(),
                'title' => "Request payoff letter and cancel {$debt->name}",
            ],
            [
                'pillar_id' => $pillar->id,
                'difficulty_level' => 1,
                'points_value' => (int) ($settings['points_by_level'][0] ?? 10),
                'status' => 'pending',
            ],
        );
    }
}
