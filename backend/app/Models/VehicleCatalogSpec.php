<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'catalog_model_id',
    'category',
    'label',
    'recommended_value',
    'notes',
])]
class VehicleCatalogSpec extends Model
{
    public function catalogModel(): BelongsTo
    {
        return $this->belongsTo(VehicleCatalogModel::class, 'catalog_model_id');
    }
}
