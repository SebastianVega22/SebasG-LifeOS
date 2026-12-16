<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'debt_id',
    'transaction_id',
    'category_id',
    'description',
    'total_amount',
    'installments_count',
    'installment_amount',
    'remaining_amount',
    'remaining_installments',
    'started_month',
    'last_paid_month',
    'status',
])]
class InstallmentPlan extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'total_amount' => 'decimal:2',
            'installments_count' => 'integer',
            'installment_amount' => 'decimal:2',
            'remaining_amount' => 'decimal:2',
            'remaining_installments' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function debt(): BelongsTo
    {
        return $this->belongsTo(Debt::class);
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(BudgetCategory::class, 'category_id');
    }

    /**
     * Amount of the next installment, absorbing rounding on the last one.
     */
    public function nextInstallmentAmount(): string
    {
        if ($this->remaining_installments <= 1) {
            return (string) $this->remaining_amount;
        }

        return bccomp((string) $this->installment_amount, (string) $this->remaining_amount, 2) > 0
            ? (string) $this->remaining_amount
            : (string) $this->installment_amount;
    }
}
