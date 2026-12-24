<?php

declare(strict_types=1);

namespace Marko\Queue\Sync;

use Marko\Core\Error\LoggedExceptions;
use Marko\Queue\Exceptions\FailedJobNotStoredException;
use Marko\Queue\Exceptions\JobFailedException;
use Marko\Queue\Exceptions\SerializationException;
use Marko\Queue\FailedJobHandlerInterface;
use Marko\Queue\JobInterface;
use Marko\Queue\JobRunnerInterface;
use Marko\Queue\PushResult;
use Marko\Queue\QueueConfig;
use Marko\Queue\QueueInterface;
use Random\RandomException;
use Throwable;
use Time\Duration;

readonly class SyncQueue implements QueueInterface
{
    public function __construct(
        private JobRunnerInterface $jobRunner,
        private FailedJobHandlerInterface $failedJobHandler,
        private QueueConfig $config,
        private LoggedExceptions $loggedExceptions = new LoggedExceptions(),
    ) {}

    /**
     * Run the job immediately through the shared JobRunner, exactly as a worker runs one attempt:
     * the container passes the services handle() type-hints, for that call only.
     *
     * A job that throws has no further attempts, so it goes through the failed-job handler
     * (its failed() hook runs and JobFailedEvent is dispatched) before JobFailedException is thrown.
     * When a bound failed-job repository cannot store it, the handler's FailedJobNotStoredException is
     * thrown instead, and failed() and the event do not run.
     *
     * @throws FailedJobNotStoredException|JobFailedException|RandomException|SerializationException
     */
    public function push(
        JobInterface $job,
        ?string $queue = null,
    ): PushResult {
        $id = bin2hex(random_bytes(16));
        $job->setId($id);
        $queue ??= $this->config->queue();

        try {
            $this->jobRunner->run($job, $queue);
        } catch (Throwable $e) {
            $this->failedJobHandler->handle($job, $queue, $e);

            $jobFailed = JobFailedException::fromException(jobClass: $job::class, exception: $e);

            if ($this->loggedExceptions->has($e)) {
                $this->loggedExceptions->add($jobFailed);
            }

            throw $jobFailed;
        }

        return PushResult::pushed($id);
    }

    /**
     * The delay is not honored: the sync driver stores nothing and runs every job at push time.
     * This is the documented carve-out for development drivers whose purpose is inline execution.
     *
     * @throws FailedJobNotStoredException|JobFailedException|RandomException|SerializationException
     */
    public function later(
        Duration $delay,
        JobInterface $job,
        ?string $queue = null,
    ): PushResult {
        return $this->push($job, $queue);
    }

    /**
     * Always null: the promise holds because no job is ever queued.
     */
    public function pop(
        ?string $queue = null,
        bool $block = false,
    ): ?JobInterface {
        return null;
    }

    /**
     * Always zero: the promise holds because no job is ever queued.
     */
    public function size(
        ?string $queue = null,
    ): int {
        return 0;
    }

    /**
     * Always zero: the promise holds because no job is ever queued, so none can be cleared.
     */
    public function clear(
        ?string $queue = null,
    ): int {
        return 0;
    }

    /**
     * Always false: the sync queue never stores a job, so there is nothing to delete.
     */
    public function delete(
        string $jobId,
    ): bool {
        return false;
    }

    /**
     * Always false: QueueInterface::release() returns false when the queue holds no reserved
     * job with the job's id, and the sync queue never reserves one.
     */
    public function release(
        JobInterface $job,
        ?Duration $delay = null,
    ): bool {
        return false;
    }
}
