<?php

declare(strict_types=1);

namespace Marko\Process;

use Time\Duration;

/**
 * A point in time on the monotonic clock, so that a change of the system clock cannot stretch or cut a wait.
 *
 * @internal
 */
readonly class Deadline
{
    private function __construct(
        private int $nanoseconds,
    ) {}

    public static function after(
        Duration $duration,
    ): self {
        return new self(hrtime(true) + $duration->seconds * 1_000_000_000 + $duration->nanoseconds);
    }

    public function hasPassed(): bool
    {
        return hrtime(true) >= $this->nanoseconds;
    }

    public function remainingMicroseconds(): int
    {
        return max(0, intdiv($this->nanoseconds - hrtime(true), 1000));
    }
}
