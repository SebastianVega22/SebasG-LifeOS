<?php

namespace App\Enums;

/**
 * Debt payoff strategies supported by the V2 financial engine.
 */
enum DebtStrategy: string
{
    case Snowball = 'snowball';
    case Avalanche = 'avalanche';
    case Tsunami = 'tsunami';
    case CashFlowIndex = 'cash_flow_index';
    case Consolidation = 'consolidation';

    public function label(): string
    {
        return match ($this) {
            self::Snowball => 'Snowball',
            self::Avalanche => 'Avalanche',
            self::Tsunami => 'Tsunami',
            self::CashFlowIndex => 'Cash-flow index',
            self::Consolidation => 'Strategic consolidation',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Snowball => 'Clears the smallest balance first to free up minimum payments quickly.',
            self::Avalanche => 'Clears the highest interest rate first to minimize total interest.',
            self::Tsunami => 'Clears the most emotionally stressful and informal debts first.',
            self::CashFlowIndex => 'Clears the debt that frees the most monthly cash per peso owed.',
            self::Consolidation => 'Merges expensive debts into a single cheaper obligation.',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(
            static fn (self $strategy): string => $strategy->value,
            self::cases(),
        );
    }
}
