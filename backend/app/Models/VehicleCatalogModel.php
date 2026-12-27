<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'brand',
    'model',
    'year_from',
    'year_to',
    'engine',
    'engine_displacement',
    'fuel_type',
    'tank_capacity',
    'tank_capacity_gallons',
])]
class VehicleCatalogModel extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'year_from' => 'integer',
            'year_to' => 'integer',
            'engine_displacement' => 'integer',
            'tank_capacity' => 'decimal:2',
            'tank_capacity_gallons' => 'decimal:2',
        ];
    }

    public function specs(): HasMany
    {
        return $this->hasMany(VehicleCatalogSpec::class, 'catalog_model_id');
    }

    public function rules(): HasMany
    {
        return $this->hasMany(VehicleCatalogRule::class, 'catalog_model_id');
    }
}
