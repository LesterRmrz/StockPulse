<?php

namespace App\Support;

/**
 * Money math in whole cents.
 *
 * Prices arrive as strings like "12.50" (decimal columns). Adding floats such as
 * 0.1 + 0.2 gives 0.30000000000000004, so totals are calculated in integer cents
 * (1250) and turned back into a "12.50" string only at the end.
 */
final class Money
{
    public static function toCents(string|int|float $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    public static function fromCents(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
