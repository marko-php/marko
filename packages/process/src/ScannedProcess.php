<?php

declare(strict_types=1);

namespace Marko\Process;

/**
 * One row of the process table, as one scan saw it.
 *
 * @internal
 */
readonly class ScannedProcess
{
    private const array DEAD_STATES = ['Z', 'X'];

    /**
     * @param string $startTime Only good for comparing with the start time of the same pid in another scan
     */
    public function __construct(
        public int $pid,
        public int $parentPid,
        public string $state,
        public string $startTime,
    ) {}

    /**
     * A zombie has exited and only waits to be reaped; an init-less container never reaps it.
     */
    public function isDead(): bool
    {
        return in_array($this->state[0] ?? '', self::DEAD_STATES, true);
    }
}
