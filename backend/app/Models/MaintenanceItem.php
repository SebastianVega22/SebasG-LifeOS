<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'maintenance_log_id',
    'part_name',
    'kind',
    'brand',
    'part_number',
    'quantity',
    'unit_cost',
    'warranty_months',
    'warranty_km',
])]
class MaintenanceItem extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:2',
            'unit_cost' => 'decimal:2',
            'warranty_months' => 'integer',
            'warranty_km' => 'integer',
        ];
    }

    public function maintenanceLog(): BelongsTo
    {
        return $this->belongsTo(MaintenanceLog::class);
    }
}
