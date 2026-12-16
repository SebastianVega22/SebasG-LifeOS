<?php

namespace App\Services;

use App\Models\Debt;
use App\Models\FinancialAccount;
use App\Models\InstallmentPlan;
use App\Models\RecurringPayment;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Single place where money moves: accounts, credit cards, debts and installments.
 * Every balance change runs inside a database transaction with row locks.
 */
final class FinanceTransactionService
{
    public function __construct(
        private readonly DebtSettlementService $settlements,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function record(User $user, array $data): array
    {
        return DB::transaction(function () use ($user, $data): array {
            $type = (string) $data['type'];
            $amount = Money::normalize($data['amount']);
            $installments = max(1, (int) ($data['installments'] ?? 1));

            if (! Money::isPositive($amount)) {
                throw ValidationException::withMessages(['amount' => 'The amount must be greater than zero.']);
            }

            $account = null;
            $debt = null;
            $task = null;
            $plan = null;

            $attributes = [
                'category_id' => $data['category_id'] ?? null,
                'type' => $type,
                'amount' => $amount,
                'transaction_date' => $data['transaction_date'],
                'description' => $data['description'],
                'is_extraordinary' => (bool) ($data['is_extraordinary'] ?? false),
                'installments' => 1,
            ];

            if ($type === 'income') {
                $account = $this->lockAccount($user, $data['account_id'] ?? null, 'account_id');
                $attributes['account_id'] = $account->id;
                $attributes['debt_id'] = null;

                $account->update([
                    'balance' => Money::add(Money::normalize($account->balance), $amount),
                ]);
            } elseif ($type === 'debt_payment') {
                $debt = $this->lockDebt($user, $data['debt_id'] ?? null, 'debt_id');

                if (! empty($data['account_id'])) {
                    $account = $this->lockAccount($user, $data['account_id'], 'account_id');
                    $account->update([
                        'balance' => Money::subtract(Money::normalize($account->balance), $amount),
                    ]);
                }

                $attributes['account_id'] = $account?->id;
                $attributes['debt_id'] = $debt->id;

                $balance = Money::atLeastZero(Money::subtract(Money::normalize($debt->current_balance), $amount));
                $debt->update([
                    'current_balance' => $balance,
                    'status' => $balance === '0.00' ? 'paid_off' : $debt->status,
                ]);

                if ($balance === '0.00') {
                    $task = $this->settlements->registerCloseProtocol($user, $debt);
                }
            } else {
                // Expense. Card purchases increase the linked debt; account expenses reduce cash.
                $cardId = $data['card_id'] ?? null;

                if (! empty($cardId)) {
                    $debt = $this->lockDebt($user, $cardId, 'card_id');

                    if (! $debt->is_credit_card) {
                        throw ValidationException::withMessages(['card_id' => 'The selected debt is not a credit card.']);
                    }

                    if ($debt->status !== 'active') {
                        throw ValidationException::withMessages(['card_id' => 'The selected credit card is not active.']);
                    }

                    $this->assertAvailableCredit($debt, $amount);

                    $debt->update([
                        'current_balance' => Money::add(Money::normalize($debt->current_balance), $amount),
                    ]);

                    $attributes['account_id'] = null;
                    $attributes['debt_id'] = $debt->id;
                    $attributes['installments'] = $installments;
                } else {
                    $account = $this->lockAccount($user, $data['account_id'] ?? null, 'account_id');
                    $attributes['account_id'] = $account->id;
                    $attributes['debt_id'] = null;

                    $account->update([
                        'balance' => Money::subtract(Money::normalize($account->balance), $amount),
                    ]);
                }
            }

            $transaction = $user->transactions()->create($attributes);

            if ($type === 'expense' && $debt !== null && $debt->is_credit_card && $installments >= 2) {
                $plan = $this->createInstallmentPlan(
                    $user,
                    $debt,
                    $transaction,
                    $amount,
                    $installments,
                    (string) $data['transaction_date'],
                );
            }

            return [
                'transaction' => $transaction,
                'account' => $account?->refresh(),
                'debt' => $debt?->refresh(),
                'task' => $task,
                'plan' => $plan,
            ];
        });
    }

    /**
     * Pay one recurring monthly template and record its log for the period.
     *
     * @return array<string, mixed>
     */
    public function payRecurring(
        User $user,
        RecurringPayment $template,
        string $month,
        ?string $amount = null,
        ?int $installments = null,
        ?int $accountId = null,
    ): array {
        return DB::transaction(function () use ($user, $template, $month, $amount, $installments, $accountId): array {
            $locked = $user->recurringPayments()->lockForUpdate()->findOrFail($template->id);

            if ($user->recurringPaymentLogs()->where('recurring_payment_id', $locked->id)->where('period', $month)->exists()) {
                throw ValidationException::withMessages([
                    'template' => 'This payment is already marked as paid for that month.',
                ]);
            }

            $paymentAmount = $amount !== null ? Money::normalize($amount) : Money::normalize($locked->amount);

            if (! Money::isPositive($paymentAmount)) {
                throw ValidationException::withMessages(['amount' => 'The amount must be greater than zero.']);
            }

            $date = $this->dateInMonth($month, $locked->day_of_month);
            $description = $locked->name;
            $recordData = [
                'category_id' => $locked->category_id,
                'amount' => $paymentAmount,
                'transaction_date' => $date,
                'description' => $description,
                'is_extraordinary' => false,
            ];

            if ($locked->type === 'debt_payment') {
                $targetAccountId = $locked->account_id ?? $accountId;

                if ($targetAccountId === null) {
                    throw ValidationException::withMessages([
                        'account_id' => 'Select an account to pay this debt installment.',
                    ]);
                }

                $recordData['type'] = 'debt_payment';
                $recordData['debt_id'] = $locked->debt_id;
                $recordData['account_id'] = $targetAccountId;
                $recordData['installments'] = 1;
            } elseif ($locked->payment_method === 'credit_card') {
                $recordData['type'] = 'expense';
                $recordData['card_id'] = $locked->card_debt_id;
                $recordData['account_id'] = null;
                $recordData['installments'] = $installments ?? max(1, (int) $locked->installments);
            } else {
                $targetAccountId = $locked->account_id ?? $accountId;

                if ($targetAccountId === null) {
                    throw ValidationException::withMessages([
                        'account_id' => 'Select an account to pay this expense.',
                    ]);
                }

                $recordData['type'] = 'expense';
                $recordData['account_id'] = $targetAccountId;
                $recordData['card_id'] = null;
                $recordData['installments'] = 1;
            }

            $result = $this->record($user, $recordData);

            $log = $user->recurringPaymentLogs()->create([
                'recurring_payment_id' => $locked->id,
                'period' => $month,
                'transaction_id' => $result['transaction']->id,
                'amount' => $paymentAmount,
                'paid_at' => now(),
            ]);

            return $result + ['log' => $log];
        });
    }

    /**
     * Pay one monthly installment of a card purchase plan from an account.
     *
     * @return array<string, mixed>
     */
    public function payInstallment(User $user, int $planId, string $month, int $accountId): array
    {
        return DB::transaction(function () use ($user, $planId, $month, $accountId): array {
            $plan = $user->installmentPlans()->lockForUpdate()->findOrFail($planId);

            if ($plan->status !== 'active' || $plan->remaining_installments <= 0) {
                throw ValidationException::withMessages(['plan' => 'This installment plan is already completed.']);
            }

            if ($month < $plan->started_month) {
                throw ValidationException::withMessages(['month' => 'This month is before the first installment.']);
            }

            if ($plan->last_paid_month === $month) {
                throw ValidationException::withMessages(['plan' => 'This installment was already paid for that month.']);
            }

            $amount = Money::normalize($plan->nextInstallmentAmount());
            $paidCount = $plan->installments_count - $plan->remaining_installments + 1;
            $date = $this->dateInMonth($month, null);

            $result = $this->record($user, [
                'type' => 'debt_payment',
                'amount' => $amount,
                'transaction_date' => $date,
                'description' => "Cuota {$plan->description} ({$paidCount}/{$plan->installments_count})",
                'category_id' => $plan->category_id,
                'is_extraordinary' => false,
                'account_id' => $accountId,
                'debt_id' => $plan->debt_id,
                'installments' => 1,
            ]);

            $remainingAmount = Money::atLeastZero(Money::subtract(Money::normalize($plan->remaining_amount), $amount));
            $remainingInstallments = max(0, $plan->remaining_installments - 1);

            $plan->update([
                'remaining_amount' => $remainingAmount,
                'remaining_installments' => $remainingInstallments,
                'last_paid_month' => $month,
                'status' => $remainingInstallments === 0 ? 'completed' : 'active',
            ]);

            $result['plan'] = $plan->refresh();

            return $result;
        });
    }

    private function lockAccount(User $user, mixed $accountId, string $field): FinancialAccount
    {
        if ($accountId === null || $accountId === '') {
            throw ValidationException::withMessages([$field => 'An account is required for this movement.']);
        }

        $account = $user->financialAccounts()->lockForUpdate()->find($accountId);

        if ($account === null) {
            throw ValidationException::withMessages([$field => 'The selected account does not exist.']);
        }

        return $account;
    }

    private function lockDebt(User $user, mixed $debtId, string $field): Debt
    {
        if ($debtId === null || $debtId === '') {
            throw ValidationException::withMessages([$field => 'A debt is required for this movement.']);
        }

        $debt = $user->debts()->lockForUpdate()->find($debtId);

        if ($debt === null) {
            throw ValidationException::withMessages([$field => 'The selected debt does not exist.']);
        }

        return $debt;
    }

    private function assertAvailableCredit(Debt $card, string $amount): void
    {
        if ($card->credit_limit === null || bccomp(Money::normalize($card->credit_limit), '0', 2) <= 0) {
            return;
        }

        $available = Money::atLeastZero(Money::subtract(Money::normalize($card->credit_limit), Money::normalize($card->current_balance)));

        if (bccomp($amount, $available, 2) > 0) {
            throw ValidationException::withMessages([
                'amount' => 'Not enough available credit on this card.',
            ]);
        }
    }

    private function createInstallmentPlan(
        User $user,
        Debt $card,
        Transaction $transaction,
        string $totalAmount,
        int $installments,
        string $startDate,
    ): InstallmentPlan {
        $installmentAmount = bcdiv($totalAmount, (string) $installments, 2);

        return $user->installmentPlans()->create([
            'debt_id' => $card->id,
            'transaction_id' => $transaction->id,
            'category_id' => $transaction->category_id,
            'description' => $transaction->description,
            'total_amount' => $totalAmount,
            'installments_count' => $installments,
            'installment_amount' => bcadd($installmentAmount, '0', 2),
            'remaining_amount' => $totalAmount,
            'remaining_installments' => $installments,
            'started_month' => substr($startDate, 0, 7),
            'last_paid_month' => null,
            'status' => 'active',
        ]);
    }

    private function dateInMonth(string $month, ?int $preferredDay): string
    {
        $start = Carbon::createFromFormat('Y-m', $month)->startOfMonth();
        $daysInMonth = $start->daysInMonth;
        $day = $preferredDay !== null ? max(1, min($preferredDay, $daysInMonth)) : min(now()->day, $daysInMonth);

        return $start->copy()->day($day)->toDateString();
    }
}
