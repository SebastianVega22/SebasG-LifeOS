<?php

namespace App\Services;

use App\Models\VehicleExpense;
use App\Support\Money;

final class VehicleExpenseService
{
    /**
     * @return array<string, mixed>
     */
    public function payload(VehicleExpense $expense): array
    {
        return [
            'id' => $expense->id,
            'vehicle_id' => $expense->vehicle_id,
            'category' => $expense->category,
            'description' => $expense->description,
            'date' => $expense->date->toDateString(),
            'amount' => Money::normalize($expense->amount),
            'odometer' => $expense->odometer === null ? null : Money::normalize($expense->odometer),
            'notes' => $expense->notes,
        ];
    }
}
