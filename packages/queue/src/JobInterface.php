<?php

declare(strict_types=1);

namespace Marko\Queue;

use DateTimeImmutable;
use Time\Duration;

/**
 * A unit of work for the queue.
 *
 * A job has a public handle() method that does the work. The interface does not declare it, so each job
 * type-hints the services it needs as handle() parameters: the container resolves them for every run
 * and nothing is stored on the job. Pushing a job checks that handle() exists and is public.
 */
interface JobInterface
{
    public ?string $id { get; }

    public int $attempts { get; }

    /**
     * Maximum attempts for this job, or null to use the `queue.max_attempts` config default.
     */
    public ?int $maxAttempts { get; }

    /**
     * Seconds to wait before retrying this job after a failed attempt. It stays an int, not a Duration,
     * because a property default cannot be a Duration.
     *
     * An int is a fixed delay for every retry. A list gives the delay per attempt
     * (the first entry after attempt 1, the second after attempt 2, ...), and its
     * last value repeats once the list runs out. Null uses the `queue.backoff` config.
     *
     * @var int|list<int>|null
     */
    public array|int|null $backoff { get; }

    /**
     * Seconds one attempt of this job may run, or null to use the worker's timeout. It stays an int, not a
     * Duration, because a property default cannot be a Duration.
     */
    public ?int $timeout { get; }

    /**
     * Attempts that may end in an exception before the job fails, or null for no exception limit.
     */
    public ?int $maxExceptions { get; }

    /**
     * Attempts of this job that ended in an exception. Deliberate releases are not counted.
     */
    public int $exceptions { get; }

    /**
     * The time after which this job is no longer retried, captured once when it is dispatched,
     * or null when the job has no retry deadline.
     */
    public ?DateTimeImmutable $retryDeadline { get; }

    /**
     * Seconds to wait before running the job again, set when handle() calls release(),
     * or null when the job did not ask to be released.
     */
    public ?int $releaseDelay { get; }

    public function setId(string $id): void;

    public function incrementAttempts(): void;

    public function resetAttempts(): void;

    /**
     * Record that an attempt of this job ended in an exception.
     */
    public function incrementExceptions(): void;

    /**
     * Start the exception count again from zero, as queue:retry does before pushing a failed job back.
     */
    public function resetExceptions(): void;

    /**
     * Store the retry deadline captured when the job is dispatched. It is not re-evaluated on later attempts.
     */
    public function setRetryDeadline(DateTimeImmutable $deadline): void;

    /**
     * Remove the retry deadline, so the next push captures a fresh one, as queue:retry does.
     */
    public function clearRetryDeadline(): void;

    /**
     * Ask, from inside handle(), to be released back to the queue after the given delay, without throwing.
     * Null and a zero Duration both mean "run again now".
     */
    public function release(?Duration $delay = null): void;

    /**
     * Withdraw a release request, so the next attempt starts without one.
     */
    public function clearRelease(): void;

    public function serialize(): string;

    public static function unserialize(string $data): static;
}
