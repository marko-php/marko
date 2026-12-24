<?php

declare(strict_types=1);

namespace Marko\Queue;

use Marko\Core\Error\LoggedExceptions;
use Marko\Core\Event\EventDispatcherInterface;
use Marko\Core\Exceptions\DetailedExceptionInterface;
use Marko\Log\Contracts\LoggerInterface;
use Marko\Queue\Event\JobFailedEvent;
use Marko\Queue\Exceptions\FailedJobNotStoredException;
use Marko\Queue\Exceptions\SerializationException;
use Psr\Clock\ClockInterface;
use Throwable;

class FailedJobHandler implements FailedJobHandlerInterface
{
    public function __construct(
        private readonly FailedJobRepositoryInterface $failedJobRepository,
        private readonly JobEnvelope $jobEnvelope,
        private readonly JobRunnerInterface $jobRunner,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly LoggedExceptions $loggedExceptions = new LoggedExceptions(),
    ) {}

    /**
     * A failed() hook that throws is logged with the job's class and id and does not stop the
     * event or the caller: one broken cleanup must not take down a long-running worker.
     *
     * A job that cannot be stored is a real error, so it throws instead: failed() is not called and the
     * event is not dispatched, so failed() never runs twice for a job that is failed again later.
     *
     * @throws FailedJobNotStoredException|SerializationException
     */
    public function handle(
        JobInterface $job,
        string $queue,
        Throwable $exception,
        string $note = '',
    ): void {
        $this->store($job, $queue, $exception, $note);
        $this->logFailure($job, $queue, $exception);

        if ($job instanceof FailableJobInterface) {
            $this->callFailedHook($job, $exception);
        }

        $this->eventDispatcher->dispatch(new JobFailedEvent($job, $queue, $exception));
    }

    /**
     * @throws FailedJobNotStoredException|SerializationException
     */
    public function handleUndecodablePayload(
        string $jobId,
        string $queue,
        string $payload,
        Throwable $reason,
    ): void {
        $failedJob = new FailedJob(
            $jobId,
            $queue,
            $this->jobEnvelope->wrap(serialize([
                'undecodable_payload' => $payload,
                'reason' => $reason->getMessage(),
            ])),
            $reason->getMessage() . "\n" . $this->contextOf($reason)
                . "\n\nThe payload could not be verified or decoded and was never unserialized.",
            $this->clock->now(),
        );

        try {
            $this->failedJobRepository->store($failedJob);
        } catch (Throwable $storageError) {
            throw FailedJobNotStoredException::undecodablePayloadNotStored(
                jobId: $jobId,
                queue: $queue,
                reason: $reason,
                storageError: $storageError,
            );
        }

        $this->logger->error(sprintf(
            '[marko/queue] Payload of job %s on queue %s could not be verified or decoded and was stored as failed: %s',
            $jobId,
            $queue,
            $reason->getMessage(),
        ));
    }

    private function contextOf(
        Throwable $reason,
    ): string {
        return $reason instanceof DetailedExceptionInterface
            ? $reason->getContext()
            : '';
    }

    /**
     * Store the job in the failed-job repository.
     *
     * A job whose payload cannot be serialized (for example one holding a closure) is still
     * recorded, with a placeholder payload of its class and the serialization error, so the
     * caller can delete it and keep running. queue:retry refuses that row.
     *
     * The stored trace follows php.ini (zend.exception_ignore_args); #[SensitiveParameter] arguments stay masked.
     *
     * @throws FailedJobNotStoredException|SerializationException
     */
    private function store(
        JobInterface $job,
        string $queue,
        Throwable $e,
        string $note,
    ): void {
        $exception = $e->getMessage() . "\n" . $e->getTraceAsString() . $note;

        try {
            $serialized = $job->serialize();
        } catch (Throwable $serializationError) {
            $serialized = serialize([
                'class' => $job::class,
                'serialization_error' => $serializationError->getMessage(),
            ]);
            $exception .= "\n\nJob payload could not be serialized, so this failed job cannot be retried. "
                . 'Job class ' . $job::class . ': ' . $serializationError->getMessage();
        }

        $failedJob = new FailedJob(
            $job->id,
            $queue,
            $this->jobEnvelope->wrap($serialized),
            $exception,
            $this->clock->now(),
        );

        try {
            $this->failedJobRepository->store($failedJob);
        } catch (Throwable $storageError) {
            throw FailedJobNotStoredException::failedJobNotStored(
                jobClass: $job::class,
                jobId: $job->id,
                queue: $queue,
                jobException: $e,
                storageError: $storageError,
            );
        }
    }

    /**
     * Log the exception that failed the job, without its trace (call arguments can hold secrets), so
     * a failed() hook that throws later cannot hide the real cause.
     */
    private function logFailure(
        JobInterface $job,
        string $queue,
        Throwable $exception,
    ): void {
        $this->logger->error(sprintf(
            '[marko/queue] Job %s (id %s) failed on queue %s: %s: %s',
            $job::class,
            $job->id ?? 'none',
            $queue,
            $exception::class,
            $exception->getMessage(),
        ));
        $this->loggedExceptions->add($exception);
    }

    /**
     * Call failed() through the job runner, so the services it type-hints come from the container.
     */
    private function callFailedHook(
        FailableJobInterface&JobInterface $job,
        Throwable $exception,
    ): void {
        try {
            $this->jobRunner->callFailed($job, $exception);
        } catch (Throwable $hookError) {
            $this->logger->error(sprintf(
                '[marko/queue] failed() of job %s (id %s) threw %s: %s',
                $job::class,
                $job->id ?? 'none',
                $hookError::class,
                $hookError->getMessage(),
            ));
        }
    }
}
