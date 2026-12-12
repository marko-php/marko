<?php

declare(strict_types=1);

namespace Marko\Validation\Tests\Support;

use Closure;

/**
 * Measures how the run time of a piece of work grows with its input size, as a ratio rather than
 * in seconds, so the check holds on an idle laptop and on a saturated CI worker alike.
 */
class Growth
{
    private const int ATTEMPTS = 9;

    /**
     * How many times slower the work is for `$factor` times as many elements: about `$factor`
     * when it is linear, about `$factor` squared when it is quadratic. Both sizes are timed in turns
     * and the fastest run of each kept: load only makes a run slower, and a stall that lasts for a
     * while hits both sizes instead of every run of one of them, so a noisy neighbour cannot skew it.
     *
     * @param Closure(int): void $work Runs the work for the given number of elements
     */
    public static function ratio(
        Closure $work,
        int $size,
        int $factor = 8,
    ): float {
        $small = INF;
        $large = INF;

        for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
            $small = min($small, self::time($work, $size));
            $large = min($large, self::time($work, $size * $factor));
        }

        return $large / $small;
    }

    /**
     * @param Closure(int): void $work
     */
    private static function time(
        Closure $work,
        int $size,
    ): float {
        $start = hrtime(true);
        $work($size);

        return (float) (hrtime(true) - $start);
    }
}
