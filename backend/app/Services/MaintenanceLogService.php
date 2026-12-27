<?php

namespace App\Services;

use App\Models\MaintenanceLog;
use App\Models\Vehicle;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class MaintenanceLogService
{
    public function __construct(
        private readonly VehicleOdometerService $odometer,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function store(Vehicle $vehicle, array $data): MaintenanceLog
    {
        return DB::transaction(function () use ($vehicle, $data): MaintenanceLog {
            $attributes = $this->attributes($data);

            $this->odometer->assertCompatible(
                $vehicle,
                $attributes['odometer'],
                $attributes['date'],
                (bool) ($data['manual_odometer_correction'] ?? false),
            );

            $log = $vehicle->maintenanceLogs()->create($attributes);

            $this->replaceItems($log, $data['items'] ?? []);

            $this->syncRules($vehicle, $attributes['category']);

            $this->odometer->syncMaster($vehicle);

            return $log->load('items');
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Vehicle $vehicle, MaintenanceLog $log, array $data): MaintenanceLog
    {
        return DB::transaction(function () use ($vehicle, $log, $data): MaintenanceLog {
            $previousCategory = $log->category;

            $attributes = $this->attributes(array_merge([
                'date' => $log->date->toDateString(),
                'odometer' => $log->odometer,
                'type' => $log->type,
                'category' => $log->category,
                'shop_name' => $log->shop_name,
                'labor_cost' => $log->labor_cost,
                'parts_cost' => $log->parts_cost,
                'services_cost' => $log->services_cost,
                'notes' => $log->notes,
                'attachment_path' => $log->attachment_path,
                'attachment_name' => $log->attachment_name,
            ], $data));

            $this->odometer->assertCompatible(
                $vehicle,
                $attributes['odometer'],
                $attributes['date'],
                (bool) ($data['manual_odometer_correction'] ?? false),
                'maintenance',
                $log->id,
            );

            $log->update($attributes);

            if (array_key_exists('items', $data)) {
                $this->replaceItems($log, $data['items'] ?? []);
            } elseif (array_key_exists('parts_cost', $data) || array_key_exists('services_cost', $data)) {
                $log->forceFill([
                    'total_cost' => Money::add(
                        Money::normalize($log->labor_cost),
                        Money::add(Money::normalize($log->parts_cost), Money::normalize($log->services_cost)),
                    ),
                ])->save();
            }

            $this->syncRules($vehicle, $previousCategory);
            $this->syncRules($vehicle, $attributes['category']);

            $this->odometer->syncMaster($vehicle);

            return $log->refresh()->load('items');
        });
    }

    public function destroy(Vehicle $vehicle, MaintenanceLog $log): void
    {
        DB::transaction(function () use ($vehicle, $log): void {
            $category = $log->category;

            if ($log->attachment_path !== null) {
                Storage::disk('local')->delete($log->attachment_path);
            }

            $log->delete();

            $this->syncRules($vehicle, $category);
            $this->odometer->syncMaster($vehicle);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data): array
    {
        $hasItems = ! empty($data['items']);
        $costs = $hasItems
            ? $this->itemsCostByKind($data['items'])
            : [
                'parts' => Money::normalize($data['parts_cost'] ?? 0),
                'services' => Money::normalize($data['services_cost'] ?? 0),
            ];
        $laborCost = Money::normalize($data['labor_cost'] ?? 0);

        return [
            'date' => $data['date'],
            'odometer' => Money::normalize($data['odometer']),
            'type' => $data['type'] ?? 'preventive',
            'category' => $data['category'],
            'shop_name' => $data['shop_name'] ?? null,
            'labor_cost' => $laborCost,
            'parts_cost' => $costs['parts'],
            'services_cost' => $costs['services'],
            'total_cost' => Money::add($laborCost, Money::add($costs['parts'], $costs['services'])),
            'notes' => $data['notes'] ?? null,
            'attachment_path' => $data['attachment_path'] ?? null,
            'attachment_name' => $data['attachment_name'] ?? null,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     */
    private function replaceItems(MaintenanceLog $log, array $items): void
    {
        $log->items()->delete();

        foreach ($items as $item) {
            $kind = ($item['kind'] ?? 'part') === 'service' ? 'service' : 'part';
            $quantity = bcadd((string) ($item['quantity'] ?? 1), '0', 2);
            $unitCost = Money::normalize($item['unit_cost'] ?? 0);

            $log->items()->create([
                'part_name' => $item['part_name'],
                'kind' => $kind,
                'brand' => $item['brand'] ?? null,
                'part_number' => $item['part_number'] ?? null,
                'quantity' => $quantity,
                'unit_cost' => $unitCost,
                'warranty_months' => $item['warranty_months'] ?? null,
                'warranty_km' => $item['warranty_km'] ?? null,
            ]);
        }

        $costs = $this->itemsCostByKind($items);
        $laborCost = Money::normalize($log->labor_cost);

        $log->forceFill([
            'parts_cost' => $costs['parts'],
            'services_cost' => $costs['services'],
            'total_cost' => Money::add($laborCost, Money::add($costs['parts'], $costs['services'])),
        ])->save();
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array{parts: string, services: string}
     */
    private function itemsCostByKind(array $items): array
    {
        $parts = '0.00';
        $services = '0.00';

        foreach ($items as $item) {
            $quantity = bcadd((string) ($item['quantity'] ?? 1), '0', 2);
            $unitCost = Money::normalize($item['unit_cost'] ?? 0);
            $lineTotal = Money::normalize(bcmul($quantity, $unitCost, 2));

            if (($item['kind'] ?? 'part') === 'service') {
                $services = Money::add($services, $lineTotal);
            } else {
                $parts = Money::add($parts, $lineTotal);
            }
        }

        return ['parts' => $parts, 'services' => $services];
    }

    /**
     * A maintenance log becomes the new baseline for rules sharing its category.
     */
    private function syncRules(Vehicle $vehicle, ?string $category): void
    {
        if ($category === null || $category === '') {
            return;
        }

        $latest = $vehicle->maintenanceLogs()
            ->where('category', $category)
            ->orderByDesc('date')
            ->orderByDesc('odometer')
            ->orderByDesc('id')
            ->first();

        $rules = $vehicle->maintenanceRules()->where('category', $category)->get();

        foreach ($rules as $rule) {
            $rule->forceFill([
                'last_done_odometer' => $latest?->odometer,
                'last_done_date' => $latest?->date?->toDateString(),
            ])->save();
        }
    }
}
