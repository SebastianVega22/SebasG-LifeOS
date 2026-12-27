<?php

namespace App\Support;

use App\Models\FuelLog;
use App\Models\MaintenanceItem;
use App\Models\MaintenanceLog;
use App\Models\MaintenanceRule;
use App\Models\Vehicle;

final class VehiclePayload
{
    /**
     * @return array<string, mixed>
     */
    public static function vehicle(Vehicle $vehicle): array
    {
        return [
            'id' => $vehicle->id,
            'catalog_model_id' => $vehicle->catalog_model_id,
            'brand' => $vehicle->brand,
            'model' => $vehicle->model,
            'year' => (int) $vehicle->year,
            'plate' => $vehicle->plate,
            'plate_last_digit' => $vehicle->plate_last_digit,
            'vin' => $vehicle->vin,
            'engine_number' => $vehicle->engine_number,
            'engine_displacement' => $vehicle->engine_displacement === null ? null : Money::normalize($vehicle->engine_displacement),
            'fuel_type' => $vehicle->fuel_type,
            'tank_capacity' => $vehicle->tank_capacity === null ? null : Money::normalize($vehicle->tank_capacity),
            'volume_unit' => $vehicle->volume_unit,
            'current_odometer' => Money::normalize($vehicle->current_odometer),
            'city_pico_placa' => $vehicle->city_pico_placa,
            'pico_placa_city_id' => $vehicle->pico_placa_city_id,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function fuelLog(FuelLog $log): array
    {
        return [
            'id' => $log->id,
            'vehicle_id' => $log->vehicle_id,
            'date' => $log->date->toDateString(),
            'odometer' => Money::normalize($log->odometer),
            'volume' => bcadd((string) $log->volume, '0', 3),
            'unit_price' => Money::normalize($log->unit_price),
            'total_cost' => Money::normalize($log->total_cost),
            'is_full_tank' => (bool) $log->is_full_tank,
            'station' => $log->station,
            'fuel_grade' => $log->fuel_grade,
            'source' => $log->source,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function maintenanceLog(MaintenanceLog $log): array
    {
        return [
            'id' => $log->id,
            'vehicle_id' => $log->vehicle_id,
            'date' => $log->date->toDateString(),
            'odometer' => Money::normalize($log->odometer),
            'type' => $log->type,
            'category' => $log->category,
            'shop_name' => $log->shop_name,
            'labor_cost' => Money::normalize($log->labor_cost),
            'parts_cost' => Money::normalize($log->parts_cost),
            'services_cost' => Money::normalize($log->services_cost),
            'total_cost' => Money::normalize($log->total_cost),
            'notes' => $log->notes,
            'attachment_path' => $log->attachment_path,
            'attachment_name' => $log->attachment_name,
            'items' => $log->relationLoaded('items')
                ? $log->items->map(fn (MaintenanceItem $item): array => self::maintenanceItem($item))->all()
                : [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function maintenanceItem(MaintenanceItem $item): array
    {
        return [
            'id' => $item->id,
            'part_name' => $item->part_name,
            'kind' => $item->kind ?? 'part',
            'brand' => $item->brand,
            'part_number' => $item->part_number,
            'quantity' => bcadd((string) $item->quantity, '0', 2),
            'unit_cost' => Money::normalize($item->unit_cost),
            'warranty_months' => $item->warranty_months,
            'warranty_km' => $item->warranty_km,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function rule(MaintenanceRule $rule): array
    {
        return [
            'id' => $rule->id,
            'vehicle_id' => $rule->vehicle_id,
            'title' => $rule->title,
            'category' => $rule->category,
            'interval_km' => $rule->interval_km,
            'interval_months' => $rule->interval_months,
            'last_done_odometer' => $rule->last_done_odometer !== null ? Money::normalize($rule->last_done_odometer) : null,
            'last_done_date' => $rule->last_done_date?->toDateString(),
        ];
    }
}
