<?php

namespace App\Support;

/**
 * What a typical order looks like, as [value => weight]. Shared by the demo
 * seeder (90 days of history) and the live order simulator, so new orders look
 * like the old ones. A weight of 60 out of 100 = picked 60% of the time.
 */
final class Demand
{
    /** Most orders have one line, a few have four. */
    public const LINES_PER_ORDER = [1 => 55, 2 => 28, 3 => 12, 4 => 5];

    public const UNITS_PER_LINE = [1 => 70, 2 => 22, 3 => 8];

    public const CHANNELS = ['web' => 60, 'marketplace' => 30, 'pos' => 10];

    /**
     * Picks a key from [key => weight]: a key with weight 60 is three times as
     * likely as one with weight 20.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, int|float>  $weights
     * @return TKey
     */
    public static function pick(array $weights): int|string
    {
        $roll = mt_rand() / mt_getrandmax() * array_sum($weights);

        foreach ($weights as $key => $weight) {
            $roll -= $weight;
            if ($roll <= 0) {
                return $key;
            }
        }

        return array_key_last($weights); // rounding left a tiny remainder
    }
}
