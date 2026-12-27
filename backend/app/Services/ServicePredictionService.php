<?php

namespace App\Services;

use App\Models\Vehicle;
use Illuminate\Support\Carbon;

/**
 * Estimates when the next preventive service is due using the real monthly
 * kilometre average from full-to-full fuel logs. Whichever comes first wins:
 * projected kilometres or the rule's own date trigger.
 */
final class ServicePredictionService
{
    public function __construct(
        private readonly FuelConsumptionService $consumption,
        private readonly MaintenanceScheduleService $schedule,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function predict(Vehicle $vehicle): array
    {
        $metrics = $this->consumption->metrics($vehicle);
        $monthlyKm = $metrics['monthly_km'];
        $today = Carbon::today();

        $dailyKm = '0.000000';

        if ($monthlyKm !== null && bccomp((string) $monthlyKm, '0', 2) > 0) {
            $dailyKm = bcdiv((string) $monthlyKm, '30.4375', 6);
        }

        $predictions = [];

        foreach ($this->schedule->statuses($vehicle) as $rule) {
            $kmProjectedDays = null;
            $kmProjectedDate = null;

            if (
                $rule['km_remaining'] !== null
                && bccomp($dailyKm, '0', 6) > 0
            ) {
                if (bccomp((string) $rule['km_remaining'], '0', 2) <= 0) {
                    $kmProjectedDays = 0;
                } else {
                    $rawDays = bcdiv((string) $rule['km_remaining'], $dailyKm, 2);
                    $kmProjectedDays = (int) ceil((float) $rawDays);
                }

                $kmProjectedDate = $today->copy()->addDays($kmProjectedDays)->toDateString();
            }

            $candidates = [];

            if ($kmProjectedDays !== null) {
                $candidates[] = ['days' => $kmProjectedDays, 'source' => 'km'];
            }

            if ($rule['days_remaining'] !== null) {
                $candidates[] = ['days' => max(0, (int) $rule['days_remaining']), 'source' => 'date'];
            }

            $estimatedDays = null;
            $estimatedDate = null;
            $source = null;

            if ($candidates !== []) {
                usort($candidates, fn (array $a, array $b): int => $a['days'] <=> $b['days']);
                $estimatedDays = $candidates[0]['days'];
                $source = $candidates[0]['source'];
                $estimatedDate = $today->copy()->addDays($estimatedDays)->toDateString();
            }

            $estimatedMonths = $estimatedDays !== null
                ? round($estimatedDays / 30.4375, 1)
                : null;

            $predictions[] = [
                'rule_id' => $rule['id'],
                'title' => $rule['title'],
                'category' => $rule['category'],
                'status' => $rule['status'],
                'color' => $rule['color'],
                'km_remaining' => $rule['km_remaining'],
                'days_remaining_by_date' => $rule['days_remaining'],
                'next_due_odometer' => $rule['next_due_odometer'],
                'next_due_date' => $rule['next_due_date'],
                'estimated_days' => $estimatedDays,
                'estimated_date' => $estimatedDate,
                'estimated_months' => $estimatedMonths,
                'source' => $source,
                'message' => $this->message($rule, $estimatedMonths, $estimatedDate, $metrics['monthly_km'], $source),
            ];
        }

        return [
            'monthly_km' => $monthlyKm,
            'daily_km' => bccomp($dailyKm, '0', 6) > 0 ? bcadd($dailyKm, '0', 2) : null,
            'efficiency' => $metrics['efficiency'],
            'efficiency_unit' => $metrics['efficiency_unit'],
            'predictions' => $predictions,
        ];
    }

    /**
     * @param  array<string, mixed>  $rule
     */
    private function message(array $rule, ?float $months, ?string $date, ?string $monthlyKm, ?string $source): string
    {
        $title = (string) $rule['title'];

        if ($rule['status'] === 'overdue') {
            return "{$title} está vencido. Atiéndelo cuanto antes.";
        }

        if ($months === null || $date === null) {
            return "Registra al menos dos tanqueadas llenas para estimar cuándo te toca {$title}.";
        }

        $monthText = number_format($months, 1, '.', ',');

        if ($source === 'km' && $monthlyKm !== null) {
            return "Al ritmo actual ({$monthlyKm} km/mes), {$title} te toca en ~{$monthText} mes(es) ({$date}).";
        }

        return "Por tiempo, {$title} te toca en ~{$monthText} mes(es) ({$date}).";
    }
}
