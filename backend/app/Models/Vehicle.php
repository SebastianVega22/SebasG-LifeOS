<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'catalog_model_id',
    'brand',
    'model',
    'year',
    'plate',
    'plate_last_digit',
    'vin',
    'engine_number',
    'engine_displacement',
    'fuel_type',
    'tank_capacity',
    'volume_unit',
    'current_odometer',
    'city_pico_placa',
    'pico_placa_city_id',
])]
class Vehicle extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'engine_displacement' => 'decimal:2',
            'tank_capacity' => 'decimal:2',
            'current_odometer' => 'decimal:2',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function picoPlacaCity(): BelongsTo
    {
        return $this->belongsTo(PicoPlacaCity::class, 'pico_placa_city_id');
    }

    public function fuelLogs(): HasMany
    {
        return $this->hasMany(FuelLog::class);
    }

    public function maintenanceLogs(): HasMany
    {
        return $this->hasMany(MaintenanceLog::class);
    }

    public function maintenanceRules(): HasMany
    {
        return $this->hasMany(MaintenanceRule::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(VehicleDocument::class);
    }

    public function tireLogs(): HasMany
    {
        return $this->hasMany(TireLog::class);
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(VehicleExpense::class);
    }

    public function specs(): HasMany
    {
        return $this->hasMany(VehicleSpec::class);
    }

    public function catalogModel(): BelongsTo
    {
        return $this->belongsTo(VehicleCatalogModel::class, 'catalog_model_id');
    }
}
