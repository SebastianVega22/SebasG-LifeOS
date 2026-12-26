<?php

namespace App\Services;

use App\Models\Debt;
use App\Models\Investment;
use App\Models\User;
use App\Support\Money;

/**
 * Builds deterministic recommendations from the live financial state so the
 * report updates whenever balances, budgets, debts or investments change.
 */
final class FinanceRecommendationService
{
    public function __construct(
        private readonly FinanceSummaryService $summary,
        private readonly InvestmentCalculationService $investments,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function forUser(User $user): array
    {
        $summary = $this->summary->summary($user);
        $currency = (string) $summary['currency'];
        $activeDebts = $user->debts()->where('status', 'active')->get();
        $investmentRows = $user->investments()->orderBy('id')->get()
            ->map(fn (Investment $investment): array => $this->investments->calculate($investment));
        $investmentTotals = $this->investmentTotals($investmentRows->all());

        $items = [];

        $freeCashFlow = (string) $summary['free_cash_flow'];
        $liquidity = (string) $summary['liquidity'];
        $monthlyIncome = (string) $summary['monthly_income'];
        $minimumPayments = (string) $summary['minimum_payments'];
        $attackPower = (string) $summary['attack_power'];

        if (bccomp($freeCashFlow, '0', 2) < 0) {
            $shortfall = bcmul($freeCashFlow, '-1', 2);
            $items[] = [
                'code' => 'negative_cash_flow',
                'severity' => 'danger',
                'data' => [
                    'free_cash_flow' => $freeCashFlow,
                    'shortfall' => $shortfall,
                    'monthly_income' => $monthlyIncome,
                    'fixed_expenses' => $summary['fixed_expenses'],
                    'minimum_payments' => $minimumPayments,
                ],
            ];
        }

        if (bccomp($monthlyIncome, '0', 2) <= 0) {
            $items[] = [
                'code' => 'no_monthly_income',
                'severity' => 'warning',
                'data' => [],
            ];
        }

        if (bccomp($minimumPayments, '0', 2) > 0 && bccomp($liquidity, $minimumPayments, 2) < 0) {
            $items[] = [
                'code' => 'low_liquidity',
                'severity' => 'warning',
                'data' => [
                    'liquidity' => $liquidity,
                    'minimum_payments' => $minimumPayments,
                ],
            ];
        }

        $highestRateDebt = $activeDebts
            ->filter(fn (Debt $debt): bool => bccomp(Money::normalize($debt->interest_rate_ea), '0', 2) > 0)
            ->sortByDesc(fn (Debt $debt): float => (float) $debt->interest_rate_ea)
            ->first();

        if ($highestRateDebt instanceof Debt) {
            $items[] = [
                'code' => 'highest_rate_debt',
                'severity' => 'warning',
                'data' => [
                    'name' => $highestRateDebt->name,
                    'rate' => Money::normalize($highestRateDebt->interest_rate_ea),
                    'balance' => Money::normalize($highestRateDebt->current_balance),
                    'min_payment' => Money::normalize($highestRateDebt->min_payment),
                ],
            ];
        }

        $highestUtilizationCard = $activeDebts
            ->filter(fn (Debt $debt): bool => (bool) $debt->is_credit_card
                && $debt->credit_limit !== null
                && bccomp(Money::normalize($debt->credit_limit), '0', 2) > 0)
            ->map(function (Debt $debt): array {
                $limit = Money::normalize($debt->credit_limit);
                $balance = Money::normalize($debt->current_balance);

                return [
                    'name' => $debt->name,
                    'balance' => $balance,
                    'limit' => $limit,
                    'available' => Money::atLeastZero(Money::subtract($limit, $balance)),
                    'utilization_pct' => Money::percentOf($balance, $limit),
                ];
            })
            ->sortByDesc('utilization_pct')
            ->first();

        if (is_array($highestUtilizationCard) && $highestUtilizationCard['utilization_pct'] > 0) {
            $items[] = [
                'code' => 'credit_card_utilization',
                'severity' => $highestUtilizationCard['utilization_pct'] >= 100 ? 'danger' : 'warning',
                'data' => $highestUtilizationCard,
            ];
        }

        $alertedBudgets = collect($summary['budgets'])
            ->filter(fn (array $budget): bool => (bool) $budget['is_over_alert'])
            ->sortByDesc('used_pct')
            ->take(3);

        foreach ($alertedBudgets as $budget) {
            $items[] = [
                'code' => 'budget_alert',
                'severity' => $budget['used_pct'] >= 100 ? 'danger' : 'warning',
                'data' => [
                    'name' => $budget['name'],
                    'spent' => $budget['spent'],
                    'limit' => $budget['monthly_limit'],
                    'used_pct' => $budget['used_pct'],
                    'alert_pct' => $budget['alert_pct'],
                ],
            ];
        }

        $settings = $user->settingsWithDefaults();

        if (($settings['income_cycle'] ?? 'monthly') === 'biweekly' && bccomp($monthlyIncome, '0', 2) > 0) {
            $paydays = is_array($settings['paydays'] ?? null) ? array_values($settings['paydays']) : [];
            $incomePerPaycheck = bcdiv($monthlyIncome, '2', 2);
            $paycheckPayments = $user->recurringPayments()
                ->where('is_active', true)
                ->whereIn('paycheck', [1, 2])
                ->get();

            foreach ([1, 2] as $index => $paycheck) {
                $assigned = '0.00';

                foreach ($paycheckPayments as $payment) {
                    if ((int) $payment->paycheck === $paycheck) {
                        $assigned = bcadd($assigned, Money::normalize($payment->amount), 2);
                    }
                }

                if (bccomp($assigned, $incomePerPaycheck, 2) > 0) {
                    $items[] = [
                        'code' => 'paycheck_pressure',
                        'severity' => bccomp($assigned, $monthlyIncome, 2) > 0 ? 'danger' : 'warning',
                        'data' => [
                            'paycheck' => $paycheck,
                            'payday' => (int) ($paydays[$index] ?? ($paycheck === 1 ? 15 : 30)),
                            'total' => $assigned,
                            'income_per_paycheck' => $incomePerPaycheck,
                            'overage' => Money::subtract($assigned, $incomePerPaycheck),
                        ],
                    ];
                }
            }
        }

        if ($activeDebts->isEmpty()) {
            $items[] = [
                'code' => 'debt_free',
                'severity' => 'positive',
                'data' => [],
            ];
        }

        if (bccomp($attackPower, '0', 2) > 0) {
            $items[] = [
                'code' => 'surplus_capacity',
                'severity' => 'positive',
                'data' => [
                    'amount' => $attackPower,
                    'free_cash_flow' => $freeCashFlow,
                    'pocket_budget' => $summary['pocket_budget'],
                ],
            ];
        } elseif (bccomp($freeCashFlow, '0', 2) > 0) {
            $items[] = [
                'code' => 'positive_cash_flow',
                'severity' => 'positive',
                'data' => [
                    'amount' => $freeCashFlow,
                ],
            ];
        }

        if ($investmentTotals['count'] > 0) {
            $items[] = [
                'code' => 'investment_portfolio',
                'severity' => 'info',
                'data' => $investmentTotals,
            ];
        }

        $order = ['danger' => 0, 'warning' => 1, 'info' => 2, 'positive' => 3];
        usort($items, fn (array $left, array $right): int => ($order[$left['severity']] ?? 9) <=> ($order[$right['severity']] ?? 9));

        return [
            'currency' => $currency,
            'generated_at' => now()->toIso8601String(),
            'metrics' => [
                'liquidity' => $liquidity,
                'monthly_income' => $monthlyIncome,
                'fixed_expenses' => $summary['fixed_expenses'],
                'minimum_payments' => $minimumPayments,
                'free_cash_flow' => $freeCashFlow,
                'attack_power' => $attackPower,
                'debt_total' => $summary['debt']['total_balance'],
                'debt_count' => $summary['debt']['count'],
                'credit_available' => $summary['credit_available'],
                'investments_invested' => $investmentTotals['invested'],
                'investments_current_value' => $investmentTotals['current_value'],
                'investments_annual_return' => $investmentTotals['annual_return_amount'],
                'investments_annual_pct' => $investmentTotals['annual_return_pct'],
            ],
            'recommendations' => $items,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function investmentTotals(array $rows): array
    {
        $invested = Money::sum(array_column($rows, 'invested'));
        $currentValue = Money::sum(array_column($rows, 'current_value'));
        $annualReturn = Money::sum(array_column($rows, 'annual_return_amount'));
        $annualPct = bccomp($currentValue, '0', 2) > 0
            ? round((float) bcdiv($annualReturn, $currentValue, 8) * 100, 2)
            : 0.0;

        return [
            'count' => count($rows),
            'invested' => $invested,
            'current_value' => $currentValue,
            'unrealized_gain' => Money::subtract($currentValue, $invested),
            'annual_return_amount' => $annualReturn,
            'annual_return_pct' => $annualPct,
        ];
    }
}
