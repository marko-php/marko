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
     * `$factor` when quadratic. Load can only make a run slower, so the fastest run of each side
     * over several attempts is the cleanest one, and the ratio of those two is returned. Noise has
     * to hit every attempt of one side to change the result. The smallest ratio of the attempts
     * would be wrong: it is the one whose small side was slowed down.
     *
     * @param Closure(int): void $work Runs the work for the given number of elements
     * @param (Closure(): int)|null $cpuMicroseconds Reads the CPU clock in microseconds, the process's own by default
     */
    public static function ratio(
        Closure $work,
        int $size,
        int $factor = 8,
        ?Closure $cpuMicroseconds = null,
    ): float {
        $fastestSmall = PHP_INT_MAX;
        $fastestLarge = PHP_INT_MAX;
        $clock = $cpuMicroseconds ?? self::cpuMicroseconds(...);

        for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
            $small = self::cpuTime(static function () use ($work, $size, $factor): void {
                for ($run = 0; $run < $factor; $run++) {
                    $work($size);
                }
            }, $clock);
            $large = self::cpuTime(static fn () => $work($size * $factor), $clock);

            $fastestSmall = min($fastestSmall, $small);
            $fastestLarge = min($fastestLarge, $large);
        }

        return $fastestLarge / max($fastestSmall, 1);
    }

    /**
     * CPU time (user and system) of the closure, in microseconds.
     *
     * @param Closure(): mixed $run
     * @param Closure(): int $clock
     */
    private static function cpuTime(
        Closure $run,
        Closure $clock,
    ): int {
        $start = $clock();
        $run();

        return $clock() - $start;
    }

    private static function cpuMicroseconds(): int
    {
        $usage = getrusage();

        return ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1_000_000
            + $usage['ru_utime.tv_usec']
            + $usage['ru_stime.tv_usec'];
    }
}
