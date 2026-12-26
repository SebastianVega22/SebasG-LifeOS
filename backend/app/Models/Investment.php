<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'name',
    'type',
    'principal',
    'annual_rate',
    'term_months',
    'quantity',
    'purchase_price',
    'current_price',
    'annual_dividend',
    'expected_growth_rate',
    'expected_return_rate',
    'expense_ratio',
    'target_amount',
    'start_date',
    'notes',
])]
class Investment extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'principal' => 'decimal:2',
            'annual_rate' => 'decimal:4',
            'term_months' => 'integer',
            'quantity' => 'decimal:6',
            'purchase_price' => 'decimal:2',
            'current_price' => 'decimal:2',
            'annual_dividend' => 'decimal:2',
            'expected_growth_rate' => 'decimal:4',
            'expected_return_rate' => 'decimal:4',
            'expense_ratio' => 'decimal:4',
            'target_amount' => 'decimal:2',
            'start_date' => 'date',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
