<?php

namespace App\Services;

use App\Models\TireLog;
use App\Models\Vehicle;
use App\Support\Money;

final class TireService
{
    /**
     * @return array<string, mixed>
     */
    public function payload(TireLog $log): array
    {
        return [
            'id' => $log->id,
            'vehicle_id' => $log->vehicle_id,
            'brand' => $log->brand,
            'reference' => $log->reference,
            'size' => $log->size,
            'action' => $log->action,
            'date' => $log->date->toDateString(),
            'odometer' => Money::normalize($log->odometer),
            'cost' => Money::normalize($log->cost),
            'notes' => $log->notes,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function status(Vehicle $vehicle): array
    {
        $settings = $vehicle->user->settingsWithDefaults()['vehicle'] ?? [];
        $rotationKm = (int) ($settings['tire_rotation_km'] ?? 10000);

        $logs = $vehicle->tireLogs()
            ->orderByDesc('date')
            ->orderByDesc('odometer')
            ->orderByDesc('id')
            ->get();

        $purchase = $logs->firstWhere('action', 'purchase');
        $rotationBaseline = $logs->first(fn (TireLog $log): bool => in_array($log->action, ['purchase', 'rotation'], true));
        $lastAlignment = $logs->firstWhere('action', 'alignment');
        $lastBalancing = $logs->firstWhere('action', 'balancing');

        $currentOdometer = Money::normalize($vehicle->current_odometer);
        $kmSinceRotation = null;
        $kmUntilRotation = null;
        $needsRotation = false;

        if ($rotationBaseline !== null) {
            $baselineOdometer = Money::normalize($rotationBaseline->odometer);
            $kmSinceRotation = bcsub($currentOdometer, $baselineOdometer, 2);
            $kmUntilRotation = bcsub(
                bcadd($baselineOdometer, (string) $rotationKm, 2),
                $currentOdometer,
                2,
            );
            $needsRotation = bccomp($kmSinceRotation, (string) $rotationKm, 2) >= 0;
        }

        return [
            'rotation_interval_km' => $rotationKm,
            'current_odometer' => $currentOdometer,
            'current_tires' => $purchase === null ? null : [
                'id' => $purchase->id,
                'brand' => $purchase->brand,
                'reference' => $purchase->reference,
                'size' => $purchase->size,
                'purchase_date' => $purchase->date->toDateString(),
                'purchase_odometer' => Money::normalize($purchase->odometer),
            ],
            'rotation' => [
                'baseline_id' => $rotationBaseline?->id,
                'baseline_action' => $rotationBaseline?->action,
                'baseline_date' => $rotationBaseline?->date?->toDateString(),
                'baseline_odometer' => $rotationBaseline === null ? null : Money::normalize($rotationBaseline->odometer),
                'km_since' => $kmSinceRotation,
                'km_remaining' => $kmUntilRotation,
                'needs_rotation' => $needsRotation,
            ],
            'last_alignment' => $lastAlignment === null ? null : [
                'date' => $lastAlignment->date->toDateString(),
                'odometer' => Money::normalize($lastAlignment->odometer),
            ],
            'last_balancing' => $lastBalancing === null ? null : [
                'date' => $lastBalancing->date->toDateString(),
                'odometer' => Money::normalize($lastBalancing->odometer),
            ],
        ];
    }
}
