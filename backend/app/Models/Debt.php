<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'name',
    'creditor_type',
    'is_credit_card',
    'credit_limit',
    'initial_balance',
    'current_balance',
    'interest_rate_ea',
    'min_payment',
    'due_day',
    'emotional_stress_level',
    'is_flexible',
    'keep_after_payoff',
    'priority_order',
    'status',
])]
class Debt extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_credit_card' => 'boolean',
            'credit_limit' => 'decimal:2',
            'initial_balance' => 'decimal:2',
            'current_balance' => 'decimal:2',
            'interest_rate_ea' => 'decimal:2',
            'min_payment' => 'decimal:2',
            'due_day' => 'integer',
            'emotional_stress_level' => 'integer',
            'is_flexible' => 'boolean',
            'keep_after_payoff' => 'boolean',
            'priority_order' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function installmentPlans(): HasMany
    {
        return $this->hasMany(InstallmentPlan::class);
    }

    public function isInformal(): bool
    {
        return $this->creditor_type === 'informal';
    }
}
