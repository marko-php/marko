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
    private const int ATTEMPTS = 3;

    /**
     * How many times slower the work is for `$factor` times as many elements: about `$factor`
     * when it is linear, about `$factor` squared when it is quadratic. Each size is timed
     * several times and the fastest run kept, so a noisy neighbour cannot inflate it.
     *
     * @param Closure(int): void $work Runs the work for the given number of elements
     */
    public static function ratio(
        Closure $work,
        int $size,
        int $factor = 8,
    ): float {
        return self::fastest($work, $size * $factor) / self::fastest($work, $size);
    }

    /**
     * @param Closure(int): void $work
     */
    private static function fastest(
        Closure $work,
        int $size,
    ): float {
        $fastest = INF;

        for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
            $start = hrtime(true);
            $work($size);
            $fastest = min($fastest, (float) (hrtime(true) - $start));
        }

        return $fastest;
    }
}
