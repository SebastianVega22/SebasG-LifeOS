<?php

namespace App\Services;

use App\Models\Investment;
use App\Support\Money;

/**
 * Investment projections with annual compounding. Money is kept in decimal
 * strings through bcmath; floats are only used for dimensionless exponents and
 * display percentages.
 */
final class InvestmentCalculationService
{
    /**
     * @return array<string, mixed>
     */
    public function calculate(Investment $investment): array
    {
        return match ($investment->type) {
            'stocks' => $this->stocks($investment),
            'etf' => $this->etf($investment),
            default => $this->cdt($investment),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function cdt(Investment $investment): array
    {
        $principal = Money::normalize($investment->principal);
        $rate = $this->percent($investment->annual_rate);
        $months = max(1, (int) ($investment->term_months ?? 12));
        $termValue = $this->grow($principal, $rate, $months / 12);
        $annualReturn = $this->moneyPercent($principal, $rate);
        $target = $investment->target_amount === null ? null : Money::normalize($investment->target_amount);

        return [
            'type' => 'cdt',
            'invested' => $principal,
            'current_value' => $principal,
            'unrealized_gain' => '0.00',
            'unrealized_pct' => 0.0,
            'annual_return_amount' => $annualReturn,
            'annual_return_pct' => round($rate, 2),
            'annual_cost' => null,
            'annual_dividends' => null,
            'dividend_yield_pct' => null,
            'projected_value_1y' => $this->grow($principal, $rate, 1),
            'projected_value_3y' => $this->grow($principal, $rate, 3),
            'projected_value_5y' => $this->grow($principal, $rate, 5),
            'term_months' => $months,
            'term_value' => $termValue,
            'total_interest' => Money::subtract($termValue, $principal),
            'target_amount' => $target,
            'time_to_target_months' => $this->timeToTarget($principal, $target, $rate),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function stocks(Investment $investment): array
    {
        $quantity = $this->quantity($investment->quantity);
        $purchasePrice = Money::normalize($investment->purchase_price);
        $currentPrice = $investment->current_price === null
            ? $purchasePrice
            : Money::normalize($investment->current_price);
        $invested = $this->multiply($quantity, $purchasePrice);
        $currentValue = $this->multiply($quantity, $currentPrice);
        $gain = Money::subtract($currentValue, $invested);
        $unrealizedPct = $this->percentage($gain, $invested);
        $dividends = $this->multiply($quantity, Money::normalize($investment->annual_dividend ?? 0));
        $dividendYield = $this->percentage($dividends, $currentValue);
        $growth = $this->percent($investment->expected_growth_rate);
        $totalReturnPct = $growth + $dividendYield;
        $annualReturn = $this->moneyPercent($currentValue, $totalReturnPct);
        $target = $investment->target_amount === null ? null : Money::normalize($investment->target_amount);

        return [
            'type' => 'stocks',
            'invested' => $invested,
            'current_value' => $currentValue,
            'unrealized_gain' => $gain,
            'unrealized_pct' => $unrealizedPct,
            'annual_return_amount' => $annualReturn,
            'annual_return_pct' => round($totalReturnPct, 2),
            'annual_cost' => null,
            'annual_dividends' => $dividends,
            'dividend_yield_pct' => $dividendYield,
            'projected_value_1y' => $this->grow($currentValue, $totalReturnPct, 1),
            'projected_value_3y' => $this->grow($currentValue, $totalReturnPct, 3),
            'projected_value_5y' => $this->grow($currentValue, $totalReturnPct, 5),
            'term_months' => null,
            'term_value' => null,
            'total_interest' => null,
            'target_amount' => $target,
            'time_to_target_months' => $this->timeToTarget($currentValue, $target, $totalReturnPct),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function etf(Investment $investment): array
    {
        $units = $this->quantity($investment->quantity);
        $purchasePrice = Money::normalize($investment->purchase_price);
        $currentPrice = $investment->current_price === null
            ? $purchasePrice
            : Money::normalize($investment->current_price);
        $invested = $this->multiply($units, $purchasePrice);
        $currentValue = $this->multiply($units, $currentPrice);
        $gain = Money::subtract($currentValue, $invested);
        $unrealizedPct = $this->percentage($gain, $invested);
        $expectedReturn = $this->percent($investment->expected_return_rate);
        $expenseRatio = $this->percent($investment->expense_ratio);
        $annualCost = $this->moneyPercent($currentValue, $expenseRatio);
        $netReturn = $expectedReturn - $expenseRatio;
        $annualReturn = $this->moneyPercent($currentValue, $netReturn);
        $target = $investment->target_amount === null ? null : Money::normalize($investment->target_amount);

        return [
            'type' => 'etf',
            'invested' => $invested,
            'current_value' => $currentValue,
            'unrealized_gain' => $gain,
            'unrealized_pct' => $unrealizedPct,
            'annual_return_amount' => $annualReturn,
            'annual_return_pct' => round($netReturn, 2),
            'annual_cost' => $annualCost,
            'annual_dividends' => null,
            'dividend_yield_pct' => null,
            'projected_value_1y' => $this->grow($currentValue, $netReturn, 1),
            'projected_value_3y' => $this->grow($currentValue, $netReturn, 3),
            'projected_value_5y' => $this->grow($currentValue, $netReturn, 5),
            'term_months' => null,
            'term_value' => null,
            'total_interest' => null,
            'target_amount' => $target,
            'time_to_target_months' => $this->timeToTarget($currentValue, $target, $netReturn),
        ];
    }

    private function grow(string $amount, float $annualPct, float $years): string
    {
        $factor = max(0.0001, 1 + $annualPct / 100);
        $growth = number_format(pow($factor, $years), 10, '.', '');

        return $this->roundMoney(bcmul($amount, $growth, 8));
    }

    private function moneyPercent(string $amount, float $annualPct): string
    {
        $factor = number_format($annualPct / 100, 10, '.', '');

        return $this->roundMoney(bcmul($amount, $factor, 8));
    }

    private function multiply(string $left, string $right): string
    {
        return $this->roundMoney(bcmul($left, $right, 8));
    }

    private function percentage(string $part, string $whole): float
    {
        if (bccomp($whole, '0', 2) <= 0) {
            return 0.0;
        }

        return round((float) bcdiv($part, $whole, 8) * 100, 2);
    }

    private function timeToTarget(string $base, ?string $target, float $annualPct): ?int
    {
        if ($target === null || bccomp($target, '0', 2) <= 0 || bccomp($base, '0', 2) <= 0) {
            return null;
        }

        if (bccomp($target, $base, 2) <= 0) {
            return 0;
        }

        if ($annualPct <= 0.0) {
            return null;
        }

        $years = log((float) $target / (float) $base) / log(1 + $annualPct / 100);

        return (int) max(1, ceil($years * 12));
    }

    private function roundMoney(string $value): string
    {
        return bccomp($value, '0', 8) >= 0
            ? bcadd($value, '0.005', 2)
            : bcsub($value, '0.005', 2);
    }

    private function percent(mixed $value): float
    {
        return round((float) Money::normalize($value), 4);
    }

    private function quantity(mixed $value): string
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return '0.000000';
        }

        return bcadd((string) $value, '0', 6);
    }
}
