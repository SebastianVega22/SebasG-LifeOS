<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'catalog_model_id',
    'title',
    'category',
    'interval_km',
    'interval_months',
])]
class VehicleCatalogRule extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'interval_km' => 'integer',
            'interval_months' => 'integer',
        ];
    }

    public function catalogModel(): BelongsTo
    {
        return $this->belongsTo(VehicleCatalogModel::class, 'catalog_model_id');
    }
}
