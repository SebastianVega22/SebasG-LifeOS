<?php

namespace App\Services;

use App\Models\FuelLog;
use App\Models\MaintenanceLog;
use App\Models\Vehicle;
use App\Support\Money;
use Illuminate\Validation\ValidationException;

/**
 * Single gate for the master odometer. Every fuel log, maintenance log or manual
 * correction goes through here so readings stay monotonic by date.
 */
final class VehicleOdometerService
{
    public function assertCompatible(
        Vehicle $vehicle,
        string $odometer,
        string $date,
        bool $manualCorrection = false,
        ?string $ignoreType = null,
        ?int $ignoreId = null,
    ): void {
        if ($manualCorrection) {
            return;
        }

        $value = Money::normalize($odometer);

        $fuelReadings = $vehicle->fuelLogs()
            ->when($ignoreType === 'fuel' && $ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->get(['id', 'date', 'odometer']);

        $maintenanceReadings = $vehicle->maintenanceLogs()
            ->when($ignoreType === 'maintenance' && $ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->get(['id', 'date', 'odometer']);

        foreach ([$fuelReadings, $maintenanceReadings] as $readings) {
            foreach ($readings as $reading) {
                $readingDate = $reading->date->toDateString();
                $readingOdometer = Money::normalize($reading->odometer);

                $isBeforeOrSame = $readingDate <= $date;
                $isAfterOrSame = $readingDate >= $date;

                if ($isBeforeOrSame && bccomp($readingOdometer, $value, 2) > 0) {
                    throw ValidationException::withMessages([
                        'odometer' => 'The odometer cannot be lower than a reading already registered on or before this date. Use manual correction only if the previous value was a typo.',
                    ]);
                }

                if ($isAfterOrSame && bccomp($readingOdometer, $value, 2) < 0) {
                    throw ValidationException::withMessages([
                        'odometer' => 'The odometer cannot be higher than a reading already registered on or after this date. Use manual correction only if the later value was a typo.',
                    ]);
                }
            }
        }
    }

    public function syncMaster(Vehicle $vehicle): Vehicle
    {
        $fuelMax = $vehicle->fuelLogs()->max('odometer');
        $maintenanceMax = $vehicle->maintenanceLogs()->max('odometer');

        $candidates = array_values(array_filter(
            [$fuelMax, $maintenanceMax],
            fn (mixed $value): bool => $value !== null && $value !== '',
        ));

        if ($candidates === []) {
            return $vehicle;
        }

        $max = Money::normalize($candidates[0]);

        foreach ($candidates as $candidate) {
            $normalized = Money::normalize($candidate);

            if (bccomp($normalized, $max, 2) > 0) {
                $max = $normalized;
            }
        }

        $vehicle->forceFill(['current_odometer' => $max])->save();

        return $vehicle->refresh();
    }
}
