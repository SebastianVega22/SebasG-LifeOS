<?php

namespace App\Services;

use App\Models\User;
use App\Support\Money;

/**
 * Builds the numbers behind the finance dashboard: liquidity, monthly flow,
 * attack power and budget consumption.
 */
final class FinanceSummaryService
{
    /**
     * @return array<string, mixed>
     */
    public function summary(User $user): array
    {
        $settings = $user->settingsWithDefaults();
        $start = now()->startOfMonth()->toDateString();
        $end = now()->endOfMonth()->toDateString();

        $accounts = $user->financialAccounts()->orderBy('id')->get();
        $liquidity = Money::sum($accounts->where('is_active', true)->pluck('balance'));

        $incomeRows = $user->transactions()
            ->where('type', 'income')
            ->whereBetween('transaction_date', [$start, $end])
            ->get(['amount', 'is_extraordinary']);

        $monthlyIncome = Money::sum($incomeRows->where('is_extraordinary', false)->pluck('amount'));
        $extraordinaryIncome = Money::sum($incomeRows->where('is_extraordinary', true)->pluck('amount'));

        $spentByCategory = $user->transactions()
            ->where('type', 'expense')
            ->whereBetween('transaction_date', [$start, $end])
            ->whereNotNull('category_id')
            ->selectRaw('category_id, sum(amount) as total')
            ->groupBy('category_id')
            ->pluck('total', 'category_id');

        $categories = $user->budgetCategories()->orderBy('id')->get();

        $budgets = [];
        $fixedExpenses = '0.00';
        $leisureAvailable = '0.00';

        foreach ($categories as $category) {
            $limit = Money::normalize($category->monthly_limit);
            $spent = Money::normalize($spentByCategory->get($category->id));
            $remaining = Money::atLeastZero(Money::subtract($limit, $spent));

            if ($category->type === 'fixed_expense') {
                $fixedExpenses = Money::add($fixedExpenses, $limit);
            }

            if ($category->type === 'leisure_rewards') {
                $leisureAvailable = Money::add($leisureAvailable, $remaining);
            }

            $budgets[] = [
                'id' => $category->id,
                'name' => $category->name,
                'type' => $category->type,
                'monthly_limit' => $limit,
                'spent' => $spent,
                'remaining' => $remaining,
                'used_pct' => Money::percentOf($spent, $limit),
                'alert_pct' => (int) $category->alert_pct,
                'is_over_alert' => $limit !== '0.00'
                    && Money::percentOf($spent, $limit) >= (float) $category->alert_pct,
            ];
        }

        $debts = $user->debts()->get();
        $activeDebts = $debts->where('status', 'active');

        $minimumPayments = Money::sum($activeDebts->pluck('min_payment'));
        $debtBalance = Money::sum($activeDebts->pluck('current_balance'));
        $highestRate = $activeDebts->max('interest_rate_ea');

        $activeCards = $activeDebts->where('is_credit_card', true);
        $creditAvailable = '0.00';

        foreach ($activeCards as $card) {
            $limit = $card->credit_limit === null ? null : Money::normalize($card->credit_limit);

            if ($limit !== null && bccomp($limit, '0', 2) > 0) {
                $creditAvailable = Money::add(
                    $creditAvailable,
                    Money::atLeastZero(Money::subtract($limit, Money::normalize($card->current_balance))),
                );
            }
        }

        $freeCashFlow = Money::subtract(
            Money::subtract($monthlyIncome, $fixedExpenses),
            $minimumPayments,
        );

        $pocketBudget = Money::normalize($settings['pocket_budget']);
        $attackPower = Money::atLeastZero(Money::subtract($freeCashFlow, $pocketBudget));

        return [
            'currency' => $settings['currency'],
            'liquidity' => $liquidity,
            'monthly_income' => $monthlyIncome,
            'extraordinary_income' => $extraordinaryIncome,
            'fixed_expenses' => $fixedExpenses,
            'minimum_payments' => $minimumPayments,
            'free_cash_flow' => $freeCashFlow,
            'pocket_budget' => $pocketBudget,
            'attack_power' => $attackPower,
            'leisure_available' => $leisureAvailable,
            'credit_available' => $creditAvailable,
            'credit_cards' => $activeCards->count(),
            'strategy' => $settings['debt_strategy'],
            'debt' => [
                'count' => $activeDebts->count(),
                'total_balance' => $debtBalance,
                'highest_rate' => $highestRate === null ? null : Money::normalize($highestRate),
            ],
            'budgets' => $budgets,
            'accounts' => $accounts->map(fn ($account): array => [
                'id' => $account->id,
                'name' => $account->name,
                'type' => $account->type,
                'balance' => Money::normalize($account->balance),
                'is_active' => (bool) $account->is_active,
            ])->all(),
        ];
    }
}
