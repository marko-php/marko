<?php

declare(strict_types=1);

namespace Marko\Queue;

use DateTimeImmutable;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Marko\Queue\Exceptions\QueueException;
use Time\Duration;

abstract class Job implements JobInterface
{
    public private(set) ?string $id = null;

    public private(set) int $attempts = 0;

    public protected(set) ?int $maxAttempts = null;

    /**
     * @var int|list<int>|null
     */
    public protected(set) array|int|null $backoff = null;

    public protected(set) ?int $timeout = null;

    public protected(set) ?int $maxExceptions = null;

    public private(set) int $exceptions = 0;

    public private(set) ?DateTimeImmutable $retryDeadline = null;

    public private(set) ?int $releaseDelay = null;

    /**
     * The owner token of a UniqueJobInterface job's lock, set when it is pushed.
     */
    public private(set) ?string $uniqueLockOwner = null;

    public function setId(
        string $id,
    ): void {
        $this->id = $id;
    }

    public function incrementAttempts(): void
    {
        $this->attempts++;
    }

    public function resetAttempts(): void
    {
        $this->attempts = 0;
    }

    public function incrementExceptions(): void
    {
        $this->exceptions++;
    }

    public function resetExceptions(): void
    {
        $this->exceptions = 0;
    }

    public function setRetryDeadline(
        DateTimeImmutable $deadline,
    ): void {
        $this->retryDeadline = $deadline;
    }

    public function clearRetryDeadline(): void
    {
        $this->retryDeadline = null;
    }

    /**
     * Record a release request. Nothing is thrown: the worker acts on the request after handle() returns.
     *
     * The delay is stored as whole seconds, rounded up, because a job's own state stays an integer.
     *
     * @throws QueueException|InvalidDurationException
     */
    public function release(
        ?Duration $delay = null,
    ): void {
        if ($delay?->negative) {
            throw QueueException::invalidReleaseDelay(jobClass: static::class, delay: $delay);
        }

        $this->releaseDelay = $delay === null ? 0 : Durations::toSeconds($delay);
    }

    public function clearRelease(): void
    {
        $this->releaseDelay = null;
    }

    /**
     * Store the owner token of the unique-job lock taken when this job is pushed.
     */
    public function setUniqueLockOwner(
        string $owner,
    ): void {
        $this->uniqueLockOwner = $owner;
    }

    public function serialize(): string
    {
        return serialize($this);
    }

    public static function unserialize(
        string $data,
    ): static {
        return unserialize($data);
    }
}
