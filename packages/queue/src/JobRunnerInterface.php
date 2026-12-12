<?php

declare(strict_types=1);

namespace Marko\Queue;

use Throwable;

/**
 * Runs one attempt of a job. The worker and the sync driver both run jobs through it,
 * so the attempt lifecycle is defined in one place.
 */
interface JobRunnerInterface
{
    /**
     * Run one attempt of the job: count the attempt, call handle() with the services it type-hints, and count
     * an exception before rethrowing it. JobProcessingEvent is dispatched before handle() and JobProcessedEvent
     * after it returns, both carrying $queue: the queue the job was taken from (or, for the sync
     * driver, pushed onto).
     *
     * @throws Throwable Whatever handle() throws
     */
    public function run(
        JobInterface $job,
        string $queue,
    ): void;

    /**
     * Call failed() of a failable job: the Throwable goes in as its first parameter, whatever it is called,
     * and the container resolves the others.
     *
     * @throws Throwable Whatever failed() throws, or the container's error when a service cannot be built
     */
    public function callFailed(
        FailableJobInterface&JobInterface $job,
        Throwable $exception,
    ): void;
}
