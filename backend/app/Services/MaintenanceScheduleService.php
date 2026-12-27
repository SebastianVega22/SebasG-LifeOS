<?php

namespace App\Services;

use App\Models\MaintenanceRule;
use App\Models\Vehicle;
use App\Support\Money;
use Illuminate\Support\Carbon;

/**
 * Traffic light for preventive maintenance: whichever comes first, kilometres
 * or months. Thresholds come from users.settings.vehicle.
 */
final class MaintenanceScheduleService
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function statuses(Vehicle $vehicle): array
    {
        $settings = $vehicle->user->settingsWithDefaults()['vehicle'] ?? [];
        $nearKmPct = (float) ($settings['near_km_pct'] ?? 10);
        $nearDays = (int) ($settings['near_days'] ?? 30);
        $today = Carbon::today();
        $currentOdometer = Money::normalize($vehicle->current_odometer);

        return $vehicle->maintenanceRules()
            ->orderBy('id')
            ->get()
            ->map(function (MaintenanceRule $rule) use ($nearKmPct, $nearDays, $today, $currentOdometer): array {
                $kmStatus = null;
                $kmRemaining = null;
                $kmUsedPct = null;
                $nextDueOdometer = null;
                $lastOdometer = $rule->last_done_odometer !== null
                    ? Money::normalize($rule->last_done_odometer)
                    : $currentOdometer;

                if ($rule->interval_km !== null && $rule->interval_km > 0) {
                    $interval = (string) $rule->interval_km;
                    $kmRemaining = bcsub(
                        bcadd($lastOdometer, $interval, 2),
                        $currentOdometer,
                        2,
                    );
                    $nextDueOdometer = Money::normalize(bcadd($lastOdometer, $interval, 2));
                    $used = bcsub($currentOdometer, $lastOdometer, 2);
                    $kmUsedPct = round((float) bcdiv($used, $interval, 6) * 100, 1);

                    $nearThreshold = bcmul($interval, (string) ($nearKmPct / 100), 2);

                    if (bccomp($kmRemaining, '0', 2) < 0) {
                        $kmStatus = 'overdue';
                    } elseif (bccomp($kmRemaining, $nearThreshold, 2) <= 0) {
                        $kmStatus = 'near';
                    } else {
                        $kmStatus = 'ok';
                    }
                }

                $dateStatus = null;
                $daysRemaining = null;
                $nextDueDate = null;

                if ($rule->interval_months !== null && $rule->interval_months > 0) {
                    $baseDate = $rule->last_done_date !== null ? $rule->last_done_date->copy() : $today->copy();
                    $nextDueDate = $baseDate->addMonthsNoOverflow($rule->interval_months)->startOfDay();

                    if ($nextDueDate->greaterThanOrEqualTo($today)) {
                        $daysRemaining = (int) $today->diffInDays($nextDueDate);
                    } else {
                        $daysRemaining = -(int) $nextDueDate->diffInDays($today);
                    }

                    if ($daysRemaining < 0) {
                        $dateStatus = 'overdue';
                    } elseif ($daysRemaining <= $nearDays) {
                        $dateStatus = 'near';
                    } else {
                        $dateStatus = 'ok';
                    }
                }

                $status = $this->worst($kmStatus, $dateStatus);
                $reason = 'none';

                if ($status !== 'ok') {
                    if ($kmStatus === $status && $dateStatus === $status) {
                        $reason = 'both';
                    } elseif ($kmStatus === $status) {
                        $reason = 'km';
                    } else {
                        $reason = 'date';
                    }
                }

                return [
                    'id' => $rule->id,
                    'title' => $rule->title,
                    'category' => $rule->category,
                    'interval_km' => $rule->interval_km,
                    'interval_months' => $rule->interval_months,
                    'last_done_odometer' => $rule->last_done_odometer !== null ? Money::normalize($rule->last_done_odometer) : null,
                    'last_done_date' => $rule->last_done_date?->toDateString(),
                    'km_remaining' => $kmRemaining,
                    'km_used_pct' => $kmUsedPct,
                    'next_due_odometer' => $nextDueOdometer,
                    'days_remaining' => $daysRemaining,
                    'next_due_date' => $nextDueDate?->toDateString(),
                    'status' => $status,
                    'color' => $this->color($status),
                    'reason' => $reason,
                ];
            })
            ->all();
    }

    private function worst(?string $kmStatus, ?string $dateStatus): string
    {
        $rank = ['ok' => 0, 'near' => 1, 'overdue' => 2];
        $worst = 'ok';

        foreach ([$kmStatus, $dateStatus] as $status) {
            if ($status !== null && $rank[$status] > $rank[$worst]) {
                $worst = $status;
            }
        }

        return $worst;
    }

    private function color(string $status): string
    {
        return match ($status) {
            'overdue' => 'red',
            'near' => 'yellow',
            default => 'green',
        };
    }
}
