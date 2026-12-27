<?php

namespace App\Services;

use App\Models\FuelLog;
use App\Models\Vehicle;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

final class FuelLogService
{
    public function __construct(
        private readonly VehicleOdometerService $odometer,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function store(Vehicle $vehicle, array $data): FuelLog
    {
        return DB::transaction(function () use ($vehicle, $data): FuelLog {
            $attributes = $this->attributes($data);

            $this->odometer->assertCompatible(
                $vehicle,
                $attributes['odometer'],
                $attributes['date'],
                (bool) ($data['manual_odometer_correction'] ?? false),
            );

            $log = $vehicle->fuelLogs()->create($attributes);

            $this->odometer->syncMaster($vehicle);

            return $log->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Vehicle $vehicle, FuelLog $log, array $data): FuelLog
    {
        return DB::transaction(function () use ($vehicle, $log, $data): FuelLog {
            $attributes = $this->attributes($data + [
                'date' => $log->date->toDateString(),
                'odometer' => $log->odometer,
                'volume' => $log->volume,
                'unit_price' => $log->unit_price,
                'total_cost' => $log->total_cost,
            ]);

            $this->odometer->assertCompatible(
                $vehicle,
                $attributes['odometer'],
                $attributes['date'],
                (bool) ($data['manual_odometer_correction'] ?? false),
                'fuel',
                $log->id,
            );

            $log->update($attributes);

            $this->odometer->syncMaster($vehicle);

            return $log->refresh();
        });
    }

    public function destroy(Vehicle $vehicle, FuelLog $log): void
    {
        DB::transaction(function () use ($vehicle, $log): void {
            $log->delete();
            $this->odometer->syncMaster($vehicle);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data): array
    {
        $volume = bcadd((string) $data['volume'], '0', 3);
        $hasTotal = array_key_exists('total_cost', $data) && $data['total_cost'] !== null;
        $hasUnitPrice = array_key_exists('unit_price', $data) && $data['unit_price'] !== null;
        $unitPrice = $hasUnitPrice ? Money::normalize($data['unit_price']) : '0.00';
        $totalCost = $hasTotal
            ? Money::normalize($data['total_cost'])
            : Money::normalize(bcmul($volume, $unitPrice, 2));

        if (! $hasUnitPrice && bccomp($volume, '0', 3) > 0) {
            $unitPrice = Money::normalize(bcdiv($totalCost, $volume, 2));
        }

        return [
            'date' => $data['date'],
            'odometer' => Money::normalize($data['odometer']),
            'volume' => $volume,
            'unit_price' => $unitPrice,
            'total_cost' => $totalCost,
            'is_full_tank' => (bool) ($data['is_full_tank'] ?? true),
            'station' => $data['station'] ?? null,
            'fuel_grade' => $data['fuel_grade'] ?? null,
            'source' => in_array($data['source'] ?? 'app', ['app', 'telegram'], true)
                ? (string) ($data['source'] ?? 'app')
                : 'app',
        ];
    }
}
