<?php

declare(strict_types=1);

namespace Marko\Queue\StopCondition;

use Marko\Core\Time\Durations;
use Marko\Queue\WorkerRunState;
use Marko\Queue\WorkerStopConditionInterface;
use Marko\Queue\WorkerStopReason;
use Psr\Clock\ClockInterface;
use Time\Duration;
use Time\TimeException;

/**
 * Stops the worker once it has run for the --max-time Duration, so a supervisor recycles it.
 */
class MaxTimeStopCondition implements WorkerStopConditionInterface
{
    public function __construct(
        private readonly Duration $limit,
        private readonly ClockInterface $clock,
    ) {}

    /**
     * @throws TimeException
     */
    public function check(
        WorkerRunState $state,
    ): ?WorkerStopReason {
        $elapsed = Durations::between($state->startedAt, $this->clock->now());

        return $elapsed >= $this->limit ? WorkerStopReason::MaxTime : null;
    }
}
