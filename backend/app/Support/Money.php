<?php

namespace App\Support;

/**
 * Decimal helpers for money. Amounts never go through a float.
 */
final class Money
{
    public static function normalize(mixed $value): string
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return '0.00';
        }

        return bcadd((string) $value, '0', 2);
    }

    public static function add(string $left, string $right): string
    {
        return bcadd($left, $right, 2);
    }

    public static function subtract(string $left, string $right): string
    {
        return bcsub($left, $right, 2);
    }

    public static function isPositive(string $value): bool
    {
        return bccomp($value, '0', 2) > 0;
    }

    public static function atLeastZero(string $value): string
    {
        return bccomp($value, '0', 2) > 0 ? $value : '0.00';
    }

    /**
     * @param  iterable<int, mixed>  $values
     */
    public static function sum(iterable $values): string
    {
        $total = '0.00';

        foreach ($values as $value) {
            $total = bcadd($total, self::normalize($value), 2);
        }

        return $total;
    }

    public static function percentOf(string $part, string $whole): float
    {
        if (! self::isPositive($whole)) {
            return 0.0;
        }

        return round((float) bcdiv($part, $whole, 6) * 100, 1);
    }
}
