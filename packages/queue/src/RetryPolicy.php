<?php

declare(strict_types=1);

namespace Marko\Queue;

use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Marko\Queue\Exceptions\JobAttemptsExhaustedException;
use Marko\Queue\Exceptions\JobExceptionsExhaustedException;
use Marko\Queue\Exceptions\JobRetryDeadlinePassedException;
use Marko\Queue\Exceptions\QueueException;
use Psr\Clock\ClockInterface;
use Throwable;
use Time\Duration;

/**
 * Decides whether a job gets another attempt. The Worker and the drivers that check limits at pop time
 * (DatabaseQueue, RedisQueue) all ask this class, so the precedence of the limits is coded once:
 *
 * 1. a retry deadline that has passed fails the job;
 * 2. then exceptions reaching maxExceptions fail it;
 * 3. then, only when the job has no retry deadline, attempts reaching maxAttempts
 *    (or the queue.max_attempts default) fail it;
 * 4. otherwise the job is released after the delay it asked for with release(), or its backoff.
 */
class RetryPolicy
{
    /**
     * The built-in backoff curve stops at one day, so a job that keeps failing is retried about once a day
     * instead of waiting months or years. 2^14 * 10 seconds is the first step above a day.
     * Clamping the exponent keeps the shift free of overflow for any attempt count.
     */
    private const int MAX_BACKOFF_EXPONENT = 14;

    private const int MAX_BACKOFF_SECONDS = 86_400;

    private const int BASE_BACKOFF_SECONDS = 10;

    public function __construct(
        private readonly QueueConfig $config,
        private readonly ClockInterface $clock,
        private readonly BackoffValidator $backoffValidator = new BackoffValidator(),
    ) {}

    /**
     * Decide what happens after an attempt that threw $e, or that returned after asking to be released ($e null).
     *
     * A job whose backoff is invalid cannot be released, so it is failed with the backoff error.
     */
    public function decide(
        JobInterface $job,
        ?Throwable $e = null,
    ): RetryDecision {
        $failure = $this->limitReached($job);

        if ($failure !== null) {
            return RetryDecision::fail($failure);
        }

        try {
            if (
                $e === null
                && $job->releaseDelay !== null
            ) {
                return RetryDecision::release($this->releaseDelayFor($job, $job->releaseDelay));
            }

            return RetryDecision::release($this->backoffFor($job));
        } catch (QueueException $error) {
            return RetryDecision::fail($error);
        }
    }

    /**
     * The delay a job stored when it asked to be released, as a Duration.
     *
     * @throws QueueException When the stored seconds are negative or beyond what a Duration holds
     */
    private function releaseDelayFor(
        JobInterface $job,
        int $seconds,
    ): Duration {
        try {
            return Durations::ofSeconds($seconds, 'release delay of job ' . $job::class);
        } catch (InvalidDurationException $e) {
            throw QueueException::invalidStoredReleaseDelay(jobClass: $job::class, reason: $e->getMessage());
        }
    }

    /**
     * The limit the job has reached, in precedence order, or null when it may run again.
     */
    public function limitReached(
        JobInterface $job,
    ): ?QueueException {
        if ($job->retryDeadline !== null) {
            $now = $this->clock->now();

            if ($now >= $job->retryDeadline) {
                return JobRetryDeadlinePassedException::passed(
                    jobClass: $job::class,
                    jobId: $job->id,
                    deadline: $job->retryDeadline,
                    now: $now,
                );
            }
        }

        if (
            $job->maxExceptions !== null
            && $job->exceptions >= $job->maxExceptions
        ) {
            return JobExceptionsExhaustedException::exhausted(
                jobClass: $job::class,
                jobId: $job->id,
                exceptions: $job->exceptions,
                maxExceptions: $job->maxExceptions,
            );
        }

        if ($job->retryDeadline === null) {
            $maxAttempts = $this->maxAttemptsFor($job);

            if ($job->attempts >= $maxAttempts) {
                return JobAttemptsExhaustedException::exhausted(
                    jobClass: $job::class,
                    jobId: $job->id,
                    attempts: $job->attempts,
                    maxAttempts: $maxAttempts,
                );
            }
        }

        return null;
    }

    /**
     * The limit a job a driver has just reserved had already reached before this attempt started, or null when
     * it may run. Drivers that check limits at pop time (DatabaseQueue, RedisQueue) fail the job with it.
     *
     * The worker fails a job that threw or released itself on its last attempt, so a job that is out of attempts
     * at reservation had them all reserved by workers that crashed or timed out. Its attempts failure says so.
     */
    public function limitReachedOnReservation(
        JobInterface $job,
    ): ?QueueException {
        $failure = $this->limitReached($job);

        if ($failure instanceof JobAttemptsExhaustedException) {
            return JobAttemptsExhaustedException::afterCrashedReservations(
                jobId: (string) $job->id,
                attempts: $job->attempts,
                maxAttempts: $this->maxAttemptsFor($job),
            );
        }

        return $failure;
    }

    /**
     * The job's maxAttempts, or the queue.max_attempts config default.
     */
    public function maxAttemptsFor(
        JobInterface $job,
    ): int {
        return $job->maxAttempts ?? $this->config->maxAttempts();
    }

    /**
     * How long to wait before retrying a job whose latest attempt failed.
     *
     * Uses the job's $backoff, then the `queue.backoff` config, then the exponential
     * curve 2^attempts * 10 seconds, capped at one day. A list backoff is indexed by attempt and its last
     * value repeats.
     *
     * @throws QueueException When the job's $backoff or the queue.backoff config is invalid or beyond what a Duration holds
     */
    public function backoffFor(
        JobInterface $job,
    ): Duration {
        $source = $job->backoff !== null
            ? 'job ' . $job::class
            : 'config queue.backoff';
        $backoff = $job->backoff !== null
            ? $this->backoffValidator->validate($job->backoff, $source)
            : $this->config->backoff();

        if ($backoff === null) {
            $growth = 1 << clamp($job->attempts, 0, self::MAX_BACKOFF_EXPONENT);
            $seconds = min($growth * self::BASE_BACKOFF_SECONDS, self::MAX_BACKOFF_SECONDS);
        } elseif (is_int($backoff)) {
            $seconds = $backoff;
        } else {
            $seconds = $backoff[clamp($job->attempts, 1, count($backoff)) - 1];
        }

        try {
            return Durations::ofSeconds($seconds, $source);
        } catch (InvalidDurationException $e) {
            throw QueueException::invalidBackoff(source: $source, reason: $e->getMessage());
        }
    }
}
