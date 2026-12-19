<?php

declare(strict_types=1);

use Marko\Validation\Tests\Support\Growth;

/**
 * A CPU clock that only moves when the work under test moves it, so the readings carry no noise.
 */
class FakeCpuClock
{
    private int $microseconds = 0;

    public function advance(
        int $microseconds,
    ): void {
        $this->microseconds += $microseconds;
    }

    public function reading(): int
    {
        return $this->microseconds;
    }
}

it('reports 1 for work that grows linearly', function (): void {
    $clock = new FakeCpuClock();

    $ratio = Growth::ratio(
        $clock->advance(?),
        20000,
        cpuMicroseconds: $clock->reading(...),
    );

    expect($ratio)->toBe(1.0);
});

it('reports the size factor for work that grows quadratically', function (): void {
    $clock = new FakeCpuClock();

    $ratio = Growth::ratio(
        static fn (int $size) => $clock->advance($size * $size),
        400,
        cpuMicroseconds: $clock->reading(...),
    );

    expect($ratio)->toBe(8.0);
});

it('ignores an attempt in which the small runs were slowed down', function (): void {
    $factor = 8;
    $clock = new FakeCpuClock();
    $calls = 0;

    $ratio = Growth::ratio(
        static function (int $size) use ($clock, &$calls, $factor): void {
            $calls++;
            $slowdown = $calls <= $factor ? 4 : 1;

            $clock->advance($size * $size * $slowdown);
        },
        400,
        cpuMicroseconds: $clock->reading(...),
    );

    expect($ratio)->toBe(8.0);
});

it('ignores an attempt in which the large run was slowed down', function (): void {
    $factor = 8;
    $clock = new FakeCpuClock();
    $calls = 0;

    $ratio = Growth::ratio(
        static function (int $size) use ($clock, &$calls, $factor): void {
            $calls++;
            $slowdown = $calls === $factor + 1 ? 4 : 1;

            $clock->advance($size * $size * $slowdown);
        },
        400,
        cpuMicroseconds: $clock->reading(...),
    );

    expect($ratio)->toBe(8.0);
});

it('measures the CPU time of the process by default', function (): void {
    $ratio = Growth::ratio(
        static function (int $size): void {
            $sum = 0;

            for ($i = 0; $i < $size; $i++) {
                $sum += $i % 7;
            }
        },
        200000,
    );

    expect($ratio)->toBeGreaterThan(0.0)
        ->and(is_finite($ratio))->toBeTrue();
});
