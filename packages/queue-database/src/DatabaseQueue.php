<?php

declare(strict_types=1);

namespace Marko\Queue\Database;

use DateTimeImmutable;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Marko\Database\Config\DatabaseTimezoneConfig;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Connection\TransactionInterface;
use Marko\Database\Exceptions\LockException;
use Marko\Database\Query\QueryBuilderFactoryInterface;
use Marko\Queue\Exceptions\FailedJobNotStoredException;
use Marko\Queue\Exceptions\QueueException;
use Marko\Queue\Exceptions\SerializationException;
use Marko\Queue\FailedJobHandlerInterface;
use Marko\Queue\JobEnvelope;
use Marko\Queue\JobIdGenerator;
use Marko\Queue\JobInterface;
use Marko\Queue\PushResult;
use Marko\Queue\QueueInterface;
use Marko\Queue\RetryPolicy;
use Psr\Clock\ClockInterface;
use Random\RandomException;
use Time\Duration;

/**
 * Database-backed queue.
 *
 * Attempt counting: the `attempts` column is the authoritative count. Every
 * reservation increments it, so it counts attempts *started*, including ones
 * whose worker died mid-run (fatal error, OOM, SIGKILL) and never released the
 * job. The `attempts` value inside the serialized payload lags behind and is
 * brought up to the column value whenever the job is popped or released:
 *
 * - pop() hands the worker a job whose attempts equal the reservations made
 *   before this one. The worker then increments it for the current run.
 * - release() stores the job the worker hands back, whose attempts the worker
 *   has already incremented to the column value, so the count and every other
 *   piece of per-job state (exceptions, retry deadline) survive the round trip.
 * - A popped job that has already reached a RetryPolicy limit is failed
 *   through the FailedJobHandlerInterface (stored, its failed() hook called,
 *   JobFailedEvent dispatched) and deleted instead of being returned: a job
 *   past its retry deadline, or one whose earlier reservations reach its max
 *   attempts (job maxAttempts, or queue.max_attempts), so a job that always
 *   crashes its worker cannot be retried forever. A job with a retry deadline
 *   is not limited by attempts, so a polling job that releases itself many
 *   times is not failed here. This happens after the reserving transaction
 *   commits, so failed() never runs inside it. When the failed job cannot be
 *   stored, pop() throws the handler's FailedJobNotStoredException and leaves
 *   the row reserved, so it is failed again once the reservation expires.
 *
 * A reserved row whose payload fails signature verification, or verifies but is not a JobInterface, is never
 * unserialized. Once the reserving transaction has committed, pop() hands it to
 * FailedJobHandlerInterface::handleUndecodablePayload(), deletes it and goes on to the next row, so one bad row
 * cannot block the queue. When it cannot be stored, pop() throws the handler's FailedJobNotStoredException and
 * leaves the row reserved. An empty signing key is a configuration error: pop() throws SerializationException
 * before reserving anything.
 *
 * Reservation: pop() selects the next job with the query builder's
 * lockForUpdate()->skipLocked() inside a transaction, so concurrent workers
 * skip rows another worker has locked instead of waiting for them. The
 * reserving UPDATE is guarded on reserved_at as a second line of defence.
 * The query builder factory must build on the same connection the queue
 * uses, so the lock is taken inside the queue's transaction.
 *
 * Timestamps: the clock decides when something happens; DatabaseTimezoneConfig
 * (`database.timezone`, UTC by default) decides how it is written. Every stored
 * time and every cutoff it is compared with is converted to the database
 * timezone first, so a web process and a worker that load different PHP default
 * timezones agree, and DST changes never repeat or skip a stored hour (with the
 * default UTC zone).
 */
readonly class DatabaseQueue implements QueueInterface
{
    private const int DEFAULT_RETRY_AFTER_SECONDS = 90;

    /**
     * @param ?Duration $retryAfter Time before a reservation that was neither deleted nor released is reclaimed (null: 90 seconds)
     * @param array<string, Duration> $queueRetryAfters Per-queue overrides of $retryAfter, keyed by queue name
     */
    public function __construct(
        private ConnectionInterface $connection,
        private JobEnvelope $jobEnvelope,
        private FailedJobHandlerInterface $failedJobHandler,
        private QueryBuilderFactoryInterface $queryBuilderFactory,
        private ClockInterface $clock,
        private DatabaseTimezoneConfig $databaseTimezoneConfig,
        private RetryPolicy $retryPolicy,
        private string $table = 'jobs',
        private string $defaultQueue = 'default',
        private ?Duration $retryAfter = null,
        private JobIdGenerator $jobIdGenerator = new JobIdGenerator(),
        private array $queueRetryAfters = [],
    ) {}

    /**
     * @throws InvalidDurationException|QueueException|RandomException|SerializationException
     */
    public function push(
        JobInterface $job,
        ?string $queue = null,
    ): PushResult {
        return PushResult::pushed($this->insertJob($job, $queue, Duration::fromSeconds(0)));
    }

    /**
     * @throws InvalidDurationException|QueueException|RandomException|SerializationException
     */
    public function later(
        Duration $delay,
        JobInterface $job,
        ?string $queue = null,
    ): PushResult {
        return PushResult::pushed($this->insertJob($job, $queue, $delay));
    }

    /**
     * @throws InvalidDurationException|RandomException|SerializationException
     */
    private function insertJob(
        JobInterface $job,
        ?string $queue,
        Duration $delay,
    ): string {
        $id = $this->jobIdGenerator->generate();
        $job->setId($id);

        $now = $this->clock->now();
        $availableAt = $this->availableAfter($now, $delay);

        $this->connection->execute(
            "INSERT INTO {$this->table()} (id, queue, payload, attempts, reserved_at, available_at, created_at) VALUES (:id, :queue, :payload, :attempts, :reserved_at, :available_at, :created_at)",
            [
                'id' => $id,
                'queue' => $queue ?? $this->defaultQueue,
                'payload' => $this->jobEnvelope->wrap($job->serialize()),
                'attempts' => $job->attempts,
                'reserved_at' => null,
                'available_at' => $this->databaseTimezoneConfig->format($availableAt),
                'created_at' => $this->databaseTimezoneConfig->format($now),
            ],
        );

        return $id;
    }

    /**
     * The instant a job with the given delay becomes available. The column holds whole seconds, so a fractional
     * delay rounds up: a job never becomes available before its delay has passed.
     *
     * @throws InvalidDurationException
     */
    private function availableAfter(
        DateTimeImmutable $now,
        Duration $delay,
    ): DateTimeImmutable {
        return Durations::after($now, Durations::ofSeconds(Durations::toSeconds($delay), 'delay'));
    }

    /**
     * The jobs table name quoted for the connection's SQL dialect, for the raw statements. reserveNext() passes the
     * bare name to the query builder, which quotes it itself.
     */
    private function table(): string
    {
        return $this->connection->quoteIdentifier($this->table);
    }

    /**
     * @throws FailedJobNotStoredException|InvalidDurationException|LockException|SerializationException
     */
    public function pop(
        ?string $queue = null,
        bool $block = false,
    ): ?JobInterface {
        $queueName = $queue ?? $this->defaultQueue;

        while (true) {
            $job = $this->connection instanceof TransactionInterface
                ? $this->connection->transaction(
                    fn (): JobInterface|UndecodablePayload|null => $this->reserveNext($queueName),
                )
                : $this->reserveNext($queueName);

            if ($job === null) {
                return null;
            }

            if ($job instanceof UndecodablePayload) {
                $this->failedJobHandler->handleUndecodablePayload($job->id, $queueName, $job->payload, $job->reason);
                $this->delete($job->id);

                continue;
            }

            $failure = $this->retryPolicy->limitReachedOnReservation($job);

            if ($failure === null) {
                return $job;
            }

            // A limit was reached before this attempt could start: fail the job, then try the next one
            $this->failExhaustedJob($job, $queueName, $failure);
        }
    }

    /**
     * Reserve the next available job, or return null when none is available.
     *
     * @throws InvalidDurationException|LockException|SerializationException
     */
    private function reserveNext(
        string $queueName,
    ): JobInterface|UndecodablePayload|null {
        // An empty signing key is a configuration error: throw before reserving anything. After this probe, any
        // SerializationException from verifyAndUnwrap() is a problem with the payload itself.
        $this->jobEnvelope->wrap('');

        $now = $this->clock->now();
        $reclaimCutoff = Durations::before(
            $now,
            $this->queueRetryAfters[$queueName] ?? $this->retryAfter ?? Duration::fromSeconds(
                self::DEFAULT_RETRY_AFTER_SECONDS,
            ),
        );

        $row = $this->queryBuilderFactory->create()
            ->table($this->table)
            ->where('queue', '=', $queueName)
            ->where('available_at', '<=', $this->databaseTimezoneConfig->format($now))
            ->whereRaw(
                '(reserved_at IS NULL OR reserved_at <= ?)',
                [$this->databaseTimezoneConfig->format($reclaimCutoff)],
            )
            ->orderBy('available_at')
            ->orderBy('created_at')
            ->lockForUpdate()
            ->skipLocked()
            ->first();

        if ($row === null) {
            return null;
        }

        $affectedRows = $this->connection->execute(
            "UPDATE {$this->table()} SET reserved_at = :reserved_at, attempts = attempts + 1 WHERE id = :id AND (reserved_at IS NULL OR reserved_at <= :reclaim_cutoff)",
            [
                'reserved_at' => $this->databaseTimezoneConfig->format($now),
                'id' => $row['id'],
                'reclaim_cutoff' => $this->databaseTimezoneConfig->format($reclaimCutoff),
            ],
        );

        if ($affectedRows === 0) {
            return null;
        }

        try {
            $job = $this->unwrapJob($row['payload'], (int) $row['attempts']);
        } catch (SerializationException $reason) {
            return new UndecodablePayload($row['id'], $row['payload'], $reason);
        }

        $job->setId($row['id']);

        return $job;
    }

    /**
     * Fail a popped job that reached a RetryPolicy limit before this attempt started, then delete it.
     *
     * The row is still reserved, so no other worker picks it up while it is being failed. A job that
     * cannot be stored is not deleted: the handler throws first.
     *
     * @throws FailedJobNotStoredException|SerializationException
     */
    private function failExhaustedJob(
        JobInterface $job,
        string $queueName,
        QueueException $failure,
    ): void {
        $this->failedJobHandler->handle($job, $queueName, $failure);
        $this->delete($job->id);
    }

    /**
     * Verify and unserialize a stored payload, bringing its attempt count up to the given floor.
     *
     * @throws SerializationException
     */
    private function unwrapJob(
        string $payload,
        int $attempts,
    ): JobInterface {
        $job = unserialize($this->jobEnvelope->verifyAndUnwrap($payload));

        if (!$job instanceof JobInterface) {
            throw SerializationException::invalidJobData(
                'the payload is not a serialized JobInterface (got ' . get_debug_type($job) . ')',
            );
        }

        while ($job->attempts < $attempts) {
            $job->incrementAttempts();
        }

        return $job;
    }

    public function size(
        ?string $queue = null,
    ): int {
        $queueName = $queue ?? $this->defaultQueue;
        $now = $this->clock->now();

        $rows = $this->connection->query(
            "SELECT COUNT(*) as count FROM {$this->table()} WHERE queue = :queue AND reserved_at IS NULL AND available_at <= :now",
            [
                'queue' => $queueName,
                'now' => $this->databaseTimezoneConfig->format($now),
            ],
        );

        return (int) ($rows[0]['count'] ?? 0);
    }

    public function clear(
        ?string $queue = null,
    ): int {
        $queueName = $queue ?? $this->defaultQueue;

        return $this->connection->execute(
            "DELETE FROM {$this->table()} WHERE queue = :queue",
            [
                'queue' => $queueName,
            ],
        );
    }

    public function delete(
        string $jobId,
    ): bool {
        $affectedRows = $this->connection->execute(
            "DELETE FROM {$this->table()} WHERE id = :id",
            [
                'id' => $jobId,
            ],
        );

        return $affectedRows > 0;
    }

    /**
     * Release a reserved job back to the queue, storing the given job (attempts, exceptions, retry deadline)
     * in place of the payload it was reserved with.
     *
     * @throws InvalidDurationException|SerializationException
     */
    public function release(
        JobInterface $job,
        ?Duration $delay = null,
    ): bool {
        if ($job->id === null) {
            return false;
        }

        $availableAt = $this->availableAfter($this->clock->now(), $delay ?? Duration::fromSeconds(0));

        $affectedRows = $this->connection->execute(
            "UPDATE {$this->table()} SET payload = :payload, attempts = :attempts, reserved_at = :reserved_at, available_at = :available_at WHERE id = :id",
            [
                'payload' => $this->jobEnvelope->wrap($job->serialize()),
                'attempts' => $job->attempts,
                'reserved_at' => null,
                'available_at' => $this->databaseTimezoneConfig->format($availableAt),
                'id' => $job->id,
            ],
        );

        return $affectedRows > 0;
    }
}
