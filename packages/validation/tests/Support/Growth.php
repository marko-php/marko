<?php

declare(strict_types=1);

namespace Marko\Validation\Tests\Support;

use Closure;

/**
 * Measures how the cost of a piece of work grows with its input size, as a ratio rather than
 * in seconds, so the check holds on an idle laptop and on a saturated CI worker alike.
 */
class Growth
{
    private const int ATTEMPTS = 5;

    /**
     * How much more CPU time one run for `$factor` times as many elements takes than `$factor` runs
     * for `$size` elements. Both sides do the same amount of work when the cost is linear, so they
     * take equally long and load touches both alike: the ratio is about 1 when linear and about
     * `$factor` when quadratic. The smallest ratio of several attempts is kept: any clean pair
     * proves the work is linear, and quadratic work never yields one.
     *
     * @param Closure(int): void $work Runs the work for the given number of elements
     */
    public static function ratio(
        Closure $work,
        int $size,
        int $factor = 8,
    ): float {
        $smallest = INF;

        for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
            $small = self::cpuTime(static function () use ($work, $size, $factor): void {
                for ($run = 0; $run < $factor; $run++) {
                    $work($size);
                }
            });
            $large = self::cpuTime(static fn () => $work($size * $factor));

            $smallest = min($smallest, $large / max($small, 1));
        }

        return $smallest;
    }

    /**
     * CPU time (user and system) of the closure, in microseconds.
     *
     * @param Closure(): mixed $run
     */
    private static function cpuTime(
        Closure $run,
    ): int {
        $start = self::cpuMicroseconds();
        $run();

        return self::cpuMicroseconds() - $start;
    }

    private static function cpuMicroseconds(): int
    {
        $usage = getrusage();

        return ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1_000_000
            + $usage['ru_utime.tv_usec']
            + $usage['ru_stime.tv_usec'];
    }
}
