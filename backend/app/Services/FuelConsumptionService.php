<?php

namespace App\Services;

use App\Models\FuelLog;
use App\Models\Vehicle;
use App\Support\Money;
use Illuminate\Support\Carbon;

/**
 * Full-to-full consumption. Only a full tank closes a segment; partial fills
 * between two full tanks accumulate their volume so the average stays exact.
 */
final class FuelConsumptionService
{
    /**
     * @return array<string, mixed>
     */
    public function metrics(Vehicle $vehicle): array
    {
        $logs = $vehicle->fuelLogs()
            ->orderBy('date')
            ->orderBy('odometer')
            ->orderBy('id')
            ->get();

        $unit = $vehicle->volume_unit === 'l' ? 'l' : 'gal';
        $efficiencyUnit = "km/{$unit}";

        $baseline = null;
        $pendingVolume = '0.000';
        $pendingCost = '0.00';
        $segments = [];
        $totalDistance = '0.00';
        $totalVolume = '0.000';
        $totalCost = '0.00';
        $firstDate = null;
        $lastDate = null;

        foreach ($logs as $log) {
            /** @var FuelLog $log */
            if ($baseline === null) {
                if ($log->is_full_tank) {
                    $baseline = $log;
                }

                continue;
            }

            $pendingVolume = bcadd($pendingVolume, $this->volume($log), 3);
            $pendingCost = Money::add($pendingCost, Money::normalize($log->total_cost));

            if (! $log->is_full_tank) {
                continue;
            }

            $distance = bcsub(Money::normalize($log->odometer), Money::normalize($baseline->odometer), 2);

            if (bccomp($distance, '0', 2) > 0 && bccomp($pendingVolume, '0', 3) > 0) {
                $efficiency = bcdiv($distance, $pendingVolume, 4);
                $costPerKm = bcdiv($pendingCost, $distance, 4);

                $segments[] = [
                    'from_date' => $baseline->date->toDateString(),
                    'to_date' => $log->date->toDateString(),
                    'from_odometer' => Money::normalize($baseline->odometer),
                    'to_odometer' => Money::normalize($log->odometer),
                    'distance' => Money::normalize($distance),
                    'volume' => bcadd($pendingVolume, '0', 3),
                    'efficiency' => $this->round($efficiency, 2),
                    'cost' => Money::normalize($pendingCost),
                    'cost_per_km' => $this->round($costPerKm, 2),
                ];

                $totalDistance = bcadd($totalDistance, $distance, 2);
                $totalVolume = bcadd($totalVolume, $pendingVolume, 3);
                $totalCost = Money::add($totalCost, $pendingCost);
                $firstDate ??= $baseline->date->copy();
                $lastDate = $log->date->copy();
            }

            $baseline = $log;
            $pendingVolume = '0.000';
            $pendingCost = '0.00';
        }

        $efficiency = null;
        $costPerKm = null;
        $monthlyKm = null;

        if (bccomp($totalDistance, '0', 2) > 0 && bccomp($totalVolume, '0', 3) > 0) {
            $efficiency = $this->round(bcdiv($totalDistance, $totalVolume, 6), 2);
            $costPerKm = $this->round(bcdiv($totalCost, $totalDistance, 6), 2);

            /** @var Carbon|null $firstDate */
            /** @var Carbon|null $lastDate */
            $days = $firstDate !== null && $lastDate !== null
                ? (int) $firstDate->diffInDays($lastDate)
                : 0;

            if ($days > 0) {
                $daily = bcdiv($totalDistance, (string) $days, 6);
                $monthlyKm = $this->round(bcmul($daily, '30.4375', 6), 1);
            }
        }

        return [
            'volume_unit' => $unit,
            'efficiency_unit' => $efficiencyUnit,
            'efficiency' => $efficiency,
            'cost_per_km' => $costPerKm,
            'monthly_km' => $monthlyKm,
            'total_distance' => Money::normalize($totalDistance),
            'total_volume' => bcadd($totalVolume, '0', 3),
            'total_cost' => Money::normalize($totalCost),
            'pending_volume' => bcadd($pendingVolume, '0', 3),
            'segments' => $segments,
        ];
    }

    private function volume(FuelLog $log): string
    {
        return bcadd((string) $log->volume, '0', 3);
    }

    private function round(string $value, int $precision): string
    {
        $factor = bcpow('10', (string) $precision);

        return bcdiv(bcmul($value, $factor, 10), $factor, $precision);
    }
}
