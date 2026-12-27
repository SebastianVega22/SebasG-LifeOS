<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'name',
    'slug',
    'department',
    'timezone',
    'digits_by_weekday',
    'active_hours',
    'holidays',
    'source_url',
    'verified_at',
    'notes',
    'is_active',
])]
class PicoPlacaCity extends Model
{
    protected function casts(): array
    {
        return [
            'digits_by_weekday' => 'array',
            'active_hours' => 'array',
            'holidays' => 'array',
            'verified_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    public function vehicles(): HasMany
    {
        return $this->hasMany(Vehicle::class);
    }
}
