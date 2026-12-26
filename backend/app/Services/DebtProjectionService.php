<?php

namespace App\Services;

use App\Enums\DebtStrategy;
use App\Models\Debt;
use Illuminate\Support\Collection;

/**
 * Deterministic debt payoff engine for the five V2 strategies.
 *
 * Money is handled as decimal strings through bcmath so no balance ever goes
 * through a float. Floats are only used for the dimensionless monthly
 * compounding factor and for sorting by the cash-flow index.
 */
final class DebtProjectionService
{
    private const DEFAULT_MAX_MONTHS = 600;

    private const CONSOLIDATED_NAME = 'Consolidated debt';

    /**
     * @param  Collection<int, Debt>  $debts
     * @param  array<string, mixed>  $engine
     * @return array<string, mixed>
     */
    public function project(Collection $debts, string $attackPower, DebtStrategy $strategy, array $engine = []): array
    {
        $threshold = $this->normalize($engine['consolidation_threshold_ea'] ?? 22);
        $consolidationRate = $this->normalize($engine['consolidation_rate_ea'] ?? 18);
        $maxMonths = max(1, (int) ($engine['max_projection_months'] ?? self::DEFAULT_MAX_MONTHS));

        $items = $this->buildItems($debts, $strategy, $threshold, $consolidationRate);

        if ($items === []) {
            return [
                'strategy' => $strategy->value,
                'attack_power' => $this->normalize($attackPower),
                'order' => [],
                'months' => 0,
                'paid_off' => true,
                'total_interest' => '0.00',
                'total_paid' => '0.00',
                'remaining_balance' => '0.00',
                'timeline' => [],
                'debts' => [],
            ];
        }

        $initialOrder = $this->orderedKeys($items, $strategy);
        $attack = $this->normalize($attackPower);

        $timeline = [];
        $months = null;
        $totalInterest = '0.00';
        $totalPaid = '0.00';

        for ($month = 1; $month <= $maxMonths; $month++) {
            $monthInterest = '0.00';
            $monthPaid = '0.00';
            $freed = '0.00';

            // 1. Accrue interest on every open balance.
            foreach (array_keys($items) as $key) {
                $balance = $items[$key]['balance'];

                if (bccomp($balance, '0', 2) <= 0) {
                    continue;
                }

                $grown = $this->multiply($balance, $this->monthlyFactor($items[$key]['rate']));
                $interest = bcsub($grown, $balance, 2);

                $items[$key]['balance'] = $grown;
                $items[$key]['interest_paid'] = bcadd($items[$key]['interest_paid'], $interest, 2);

                $monthInterest = bcadd($monthInterest, $interest, 2);
                $totalInterest = bcadd($totalInterest, $interest, 2);
            }

            // 2. Pay the contractual minimum on each debt. Minimum payments
            // from debts that are already paid off are freed for the attack pool.
            foreach (array_keys($items) as $key) {
                $balance = $items[$key]['balance'];
                $minimum = $items[$key]['min_payment'];

                if (bccomp($balance, '0', 2) <= 0) {
                    $freed = bcadd($freed, $minimum, 2);

                    continue;
                }

                $payment = bccomp($balance, $minimum, 2) < 0 ? $balance : $minimum;

                $items[$key]['balance'] = bcsub($balance, $payment, 2);
                $items[$key]['paid'] = bcadd($items[$key]['paid'], $payment, 2);

                $monthPaid = bcadd($monthPaid, $payment, 2);
                $totalPaid = bcadd($totalPaid, $payment, 2);

                // The unused part of this month's minimum joins the attack pool.
                $freed = bcadd($freed, bcsub($minimum, $payment, 2), 2);
            }

            // 3. Throw the attack power plus freed minimums at the first debt in priority order.
            $pool = bcadd($attack, $freed, 2);
            $availablePool = $pool;

            foreach ($this->orderedKeys($items, $strategy) as $key) {
                if (bccomp($pool, '0', 2) <= 0) {
                    break;
                }

                $balance = $items[$key]['balance'];

                if (bccomp($balance, '0', 2) <= 0) {
                    continue;
                }

                $payment = bccomp($balance, $pool, 2) < 0 ? $balance : $pool;

                $items[$key]['balance'] = bcsub($balance, $payment, 2);
                $items[$key]['paid'] = bcadd($items[$key]['paid'], $payment, 2);

                $pool = bcsub($pool, $payment, 2);
                $monthPaid = bcadd($monthPaid, $payment, 2);
                $totalPaid = bcadd($totalPaid, $payment, 2);
            }

            foreach (array_keys($items) as $key) {
                if ($items[$key]['payoff_month'] === null && bccomp($items[$key]['balance'], '0', 2) <= 0) {
                    $items[$key]['payoff_month'] = $month;
                }
            }

            $timeline[] = [
                'month' => $month,
                'total_balance' => $this->totalBalance($items),
                'interest' => $monthInterest,
                'paid' => $monthPaid,
                'freed_minimums' => $freed,
                'attack_pool' => $availablePool,
            ];

            if ($this->allPaidOff($items)) {
                $months = $month;
                break;
            }
        }

        return [
            'strategy' => $strategy->value,
            'attack_power' => $attack,
            'order' => array_map(
                fn (int $key): array => $this->describeItem($items[$key]),
                $initialOrder,
            ),
            'months' => $months,
            'paid_off' => $months !== null,
            'total_interest' => $totalInterest,
            'total_paid' => $totalPaid,
            'remaining_balance' => $this->totalBalance($items),
            'timeline' => $timeline,
            'debts' => array_map(
                fn (array $item): array => [
                    'id' => $item['id'],
                    'name' => $item['name'],
                    'payoff_month' => $item['payoff_month'],
                    'interest_paid' => $item['interest_paid'],
                    'total_paid' => $item['paid'],
                ],
                array_values($items),
            ),
        ];
    }

    /**
     * @param  Collection<int, Debt>  $debts
     * @return array<int, array<string, mixed>>
     */
    private function buildItems(Collection $debts, DebtStrategy $strategy, string $threshold, string $consolidationRate): array
    {
        $items = [];

        foreach ($debts as $debt) {
            $balance = $this->normalize($debt->current_balance);

            if ($debt->status !== 'active' || bccomp($balance, '0', 2) <= 0) {
                continue;
            }

            $items[] = $this->makeItem(
                $debt->id,
                $debt->name,
                $balance,
                $debt->interest_rate_ea,
                $debt->min_payment,
                (int) $debt->emotional_stress_level,
                $debt->isInformal(),
                false,
            );
        }

        if ($strategy !== DebtStrategy::Consolidation) {
            return $items;
        }

        $expensive = array_keys(array_filter(
            $items,
            fn (array $item): bool => bccomp($item['rate'], $threshold, 2) > 0,
        ));

        if (count($expensive) < 2) {
            return $items;
        }

        $balance = '0.00';
        $minimum = '0.00';
        $stress = 1;

        foreach ($expensive as $key) {
            $balance = bcadd($balance, $items[$key]['balance'], 2);
            $minimum = bcadd($minimum, $items[$key]['min_payment'], 2);
            $stress = max($stress, $items[$key]['stress']);
        }

        foreach ($expensive as $key) {
            unset($items[$key]);
        }

        $items[] = $this->makeItem(
            null,
            self::CONSOLIDATED_NAME,
            $balance,
            $consolidationRate,
            $minimum,
            $stress,
            false,
            true,
        );

        return array_values($items);
    }

    /**
     * @return array<string, mixed>
     */
    private function makeItem(?int $id, string $name, string $balance, mixed $rate, mixed $minimum, int $stress, bool $informal, bool $consolidated): array
    {
        $rate = $this->normalize($rate);
        $minimum = $this->normalize($minimum);

        return [
            'id' => $id,
            'name' => $name,
            'balance' => $balance,
            'opening_balance' => $balance,
            'rate' => $rate,
            'min_payment' => $minimum,
            'stress' => $stress,
            'is_informal' => $informal,
            'is_consolidated' => $consolidated,
            'cfi' => bccomp($minimum, '0', 2) > 0 ? (float) bcdiv($balance, $minimum, 6) : INF,
            'paid' => '0.00',
            'interest_paid' => '0.00',
            'payoff_month' => null,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return list<int>
     */
    private function orderedKeys(array $items, DebtStrategy $strategy): array
    {
        $keys = array_keys($items);

        usort($keys, function (int $a, int $b) use ($items, $strategy): int {
            $left = $items[$a];
            $right = $items[$b];

            return match ($strategy) {
                DebtStrategy::Snowball => $this->compare($left['balance'], $right['balance'])
                    ?: ($left['name'] <=> $right['name']),
                DebtStrategy::Avalanche => $this->compare($right['rate'], $left['rate'])
                    ?: $this->compare($left['balance'], $right['balance']),
                DebtStrategy::Tsunami => ($right['stress'] <=> $left['stress'])
                    ?: ((int) $right['is_informal'] <=> (int) $left['is_informal'])
                    ?: $this->compare($left['balance'], $right['balance']),
                DebtStrategy::CashFlowIndex => ($left['cfi'] <=> $right['cfi'])
                    ?: $this->compare($left['balance'], $right['balance']),
                DebtStrategy::Consolidation => ((int) $right['is_consolidated'] <=> (int) $left['is_consolidated'])
                    ?: $this->compare($right['rate'], $left['rate']),
            };
        });

        return $keys;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function describeItem(array $item): array
    {
        return [
            'id' => $item['id'],
            'name' => $item['name'],
            'balance' => $item['opening_balance'],
            'interest_rate_ea' => $item['rate'],
            'min_payment' => $item['min_payment'],
            'emotional_stress_level' => $item['stress'],
            'is_informal' => $item['is_informal'],
            'is_consolidated' => $item['is_consolidated'],
            'cash_flow_index' => is_infinite($item['cfi']) ? null : round($item['cfi'], 2),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     */
    private function totalBalance(array $items): string
    {
        $total = '0.00';

        foreach ($items as $item) {
            $total = bcadd($total, $item['balance'], 2);
        }

        return $total;
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     */
    private function allPaidOff(array $items): bool
    {
        foreach ($items as $item) {
            if (bccomp($item['balance'], '0', 2) > 0) {
                return false;
            }
        }

        return true;
    }

    private function monthlyFactor(string $annualRate): string
    {
        $rate = (float) $annualRate;

        if ($rate <= 0.0) {
            return '1.0000000000';
        }

        return number_format(pow(1 + $rate / 100, 1 / 12), 10, '.', '');
    }

    private function normalize(mixed $value): string
    {
        $value = trim((string) $value);

        if ($value === '' || ! is_numeric($value)) {
            return '0.00';
        }

        return bcadd($value, '0', 2);
    }

    private function multiply(string $amount, string $factor): string
    {
        return $this->round(bcmul($amount, $factor, 8));
    }

    private function round(string $value): string
    {
        return bccomp($value, '0', 8) >= 0
            ? bcadd($value, '0.005', 2)
            : bcsub($value, '0.005', 2);
    }

    private function compare(string $left, string $right): int
    {
        return bccomp($left, $right, 2);
    }
}
