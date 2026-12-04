<?php

namespace App\Support;

/**
 * The median, for the everyday-spending estimate.
 *
 * The mean is the wrong tool here: one missed month, one double charge or one
 * unusually expensive week drags it enough to change the answer. The median
 * barely moves.
 */
class Statistics
{
    /** @param  list<int>  $values */
    public static function median(array $values): float
    {
        sort($values);
        $count = count($values);
        $middle = intdiv($count, 2);

        return $count % 2 === 1
            ? (float) $values[$middle]
            : ($values[$middle - 1] + $values[$middle]) / 2;
    }
}
