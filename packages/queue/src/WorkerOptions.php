<?php

declare(strict_types=1);

namespace Marko\Queue;

use Marko\Core\Time\Durations;
use Marko\Queue\Exceptions\QueueException;
use Marko\Queue\StopCondition\MaxJobsStopCondition;
use Marko\Queue\StopCondition\MaxTimeStopCondition;
use Marko\Queue\StopCondition\MemoryStopCondition;
use Psr\Clock\ClockInterface;
use Time\Duration;

/**
 * Limits for one worker run. Zero disables a limit.
 */
readonly class WorkerOptions
{
    /**
     * @param Duration|null $timeout How long one job may run before it is failed and the worker exits
     *                               (needs ext-pcntl); a job's own $timeout replaces it. Null or zero is off
     * @param int $memory Megabytes of memory after which the worker exits once the current job is done
     * @param int $maxJobs Jobs to process before the worker exits
     * @param Duration|null $maxTime How long the worker runs before it exits once the current job is done;
     *                               null or zero is off
     * @param list<WorkerStopConditionInterface> $stopConditions Extra conditions checked after the built-in limits
     * @throws QueueException When a limit is negative or a stop condition has the wrong type
     */
    public function __construct(
        public ?Duration $timeout = null,
        public int $memory = 0,
        public int $maxJobs = 0,
        public ?Duration $maxTime = null,
        public array $stopConditions = [],
    ) {
        foreach (['timeout' => $timeout, 'max-time' => $maxTime] as $name => $duration) {
            if ($duration?->negative) {
                throw QueueException::invalidWorkerOption(option: $name, value: Durations::describe($duration));
            }
        }

        $limits = ['memory' => $memory, 'max-jobs' => $maxJobs];

        foreach ($limits as $name => $value) {
            if ($value < 0) {
                throw QueueException::invalidWorkerOption(option: $name, value: (string) $value);
            }
        }

        foreach ($stopConditions as $condition) {
            if (!$condition instanceof WorkerStopConditionInterface) {
                throw QueueException::invalidStopCondition(get_debug_type($condition));
            }
        }
    }

    /**
     * The stop conditions for this run: one for each limit that is on (max-jobs, memory, max-time),
     * followed by the extra $stopConditions in the order given.
     *
     * @return list<WorkerStopConditionInterface>
     */
    public function buildStopConditions(
        ClockInterface $clock,
    ): array {
        $conditions = [];

        if ($this->maxJobs > 0) {
            $conditions[] = new MaxJobsStopCondition($this->maxJobs);
        }

        if ($this->memory > 0) {
            $conditions[] = new MemoryStopCondition($this->memory);
        }

        if (
            $this->maxTime !== null
            && $this->maxTime > Duration::fromSeconds(0)
        ) {
            $conditions[] = new MaxTimeStopCondition($this->maxTime, $clock);
        }

        return [...$conditions, ...$this->stopConditions];
    }
}
