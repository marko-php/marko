<?php

declare(strict_types=1);

use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\Core\Container\Container;
use Marko\Core\RequestStateResetter;
use Marko\Database\Config\DatabaseTimezoneConfig;
use Marko\Database\Sqlite\Connection\SqliteConnection;
use Marko\Database\Sqlite\Query\SqliteQueryBuilderFactory;
use Marko\Database\Sqlite\Sql\SqliteGenerator;
use Marko\Database\Sqlite\Tests\Fixtures\SqliteTestDatabase;
use Marko\Encryption\Config\EncryptionConfig;
use Marko\Queue\Command\RetryCommand;
use Marko\Queue\Database\DatabaseFailedJobRepository;
use Marko\Queue\Database\DatabaseQueue;
use Marko\Queue\Database\Tests\Fixtures\QueueTables;
use Marko\Queue\Database\Tests\Fixtures\TestFailedJobHandler;
use Marko\Queue\Database\Tests\Fixtures\TestRetryPolicy;
use Marko\Queue\FailedJob;
use Marko\Queue\JobEnvelope;
use Marko\Queue\JobRunner;
use Marko\Queue\QueueConfig;
use Marko\Queue\Tests\Fixtures\StoredJob;
use Marko\Queue\Tests\Fixtures\StoredJobPayloads;
use Marko\Queue\Worker;
use Marko\Queue\WorkerStopReason;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;
use Marko\Testing\Fake\FakeEventDispatcher;
use Marko\Testing\Fake\FakeLogger;

/*
 * Jobs that sat in the jobs or failed_jobs table before job delays became Time\Duration. The payloads are the
 * literal strings StoredJobPayloads captured from that release; they are put into the tables the way the old
 * code left them and are never built with serialize() here.
 */

const STORED_SQLITE_JOB_START = '2026-10-05 12:00:00';

function storedSqliteJobEnvelope(): JobEnvelope
{
    return new JobEnvelope(new EncryptionConfig(new FakeConfigRepository([
        'encryption.key' => StoredJobPayloads::ENCRYPTION_KEY,
        'encryption.previous_keys' => [],
    ])));
}

function storedSqliteJobQueue(
    SqliteConnection $connection,
    FakeClock $clock,
): DatabaseQueue {
    return new DatabaseQueue(
        connection: $connection,
        jobEnvelope: storedSqliteJobEnvelope(),
        failedJobHandler: TestFailedJobHandler::create(
            new DatabaseFailedJobRepository($connection, DatabaseTimezoneConfig::fromName('UTC')),
            storedSqliteJobEnvelope(),
            $clock,
        ),
        queryBuilderFactory: new SqliteQueryBuilderFactory($connection, new Container()),
        clock: $clock,
        databaseTimezoneConfig: DatabaseTimezoneConfig::fromName('UTC'),
        retryPolicy: TestRetryPolicy::create(3, $clock),
    );
}

/**
 * A worker over the real queue, handler, runner and retry policy, run with its default options.
 */
function storedSqliteJobWorker(
    DatabaseQueue $queue,
    SqliteConnection $connection,
    FakeClock $clock,
): Worker {
    $config = new QueueConfig(new FakeConfigRepository([
        'queue.queue' => 'default',
        'queue.max_attempts' => 3,
        'queue.retry_after' => 90,
        'queue.timeout' => 0,
    ]));
    $envelope = storedSqliteJobEnvelope();
    $events = new FakeEventDispatcher();

    return new Worker(
        $queue,
        TestFailedJobHandler::create(
            new DatabaseFailedJobRepository($connection, DatabaseTimezoneConfig::fromName('UTC')),
            $envelope,
            $clock,
        ),
        $config,
        new JobRunner(new Container(), $events),
        TestRetryPolicy::create(3, $clock),
        $clock,
        new FakeLogger(),
        new RequestStateResetter(new Container()),
    );
}

/**
 * Put a payload in the jobs table as the old release left it: one attempt reserved and released, available now.
 */
function seedStoredSqliteJob(
    SqliteConnection $connection,
    string $payload,
): void {
    $connection->execute(
        'INSERT INTO jobs (id, queue, payload, attempts, reserved_at, available_at, created_at)'
        . ' VALUES (:id, :queue, :payload, :attempts, :reserved_at, :available_at, :created_at)',
        [
            'id' => StoredJobPayloads::ID,
            'queue' => 'default',
            'payload' => $payload,
            'attempts' => 1,
            'reserved_at' => null,
            'available_at' => STORED_SQLITE_JOB_START,
            'created_at' => STORED_SQLITE_JOB_START,
        ],
    );
}

describe('database queue with jobs stored before the upgrade', function (): void {
    beforeEach(function (): void {
        StoredJob::$handled = [];
        $this->database = new SqliteTestDatabase(SqliteTestDatabase::FILE);
        QueueTables::create($this->database->connection, new SqliteGenerator(DatabaseTimezoneConfig::fromName('UTC')));
        $this->clock = new FakeClock(STORED_SQLITE_JOB_START);
    });

    afterEach(function (): void {
        $this->database->dispose();
    });

    it('pops a job stored before the upgrade with its state intact', function (): void {
        seedStoredSqliteJob($this->database->connection, StoredJobPayloads::SUCCEEDS);

        $job = storedSqliteJobQueue($this->database->connection, $this->clock)->pop();

        expect($job)->toBeInstanceOf(StoredJob::class)
            ->and($job->id)->toBe(StoredJobPayloads::ID)
            ->and($job->attempts)->toBe(1)
            ->and($job->maxAttempts)->toBe(5)
            ->and($job->backoff)->toBe([5, 30, 120])
            ->and($job->timeout)->toBe(45)
            ->and($job->releaseDelay)->toBe(30);
    });

    it('runs and deletes a job stored before the upgrade', function (): void {
        $connection = $this->database->connection;
        seedStoredSqliteJob($connection, StoredJobPayloads::SUCCEEDS);
        $queue = storedSqliteJobQueue($connection, $this->clock);

        $reason = storedSqliteJobWorker($queue, $connection, $this->clock)->work(once: true);

        expect($reason)->toBe(WorkerStopReason::Once)
            ->and(StoredJob::$handled)->toBe([StoredJob::SUCCEEDS])
            ->and($connection->query('SELECT id FROM jobs'))->toBeEmpty();
    });

    it('releases a job stored before the upgrade after the delay it asks for', function (): void {
        $connection = $this->database->connection;
        seedStoredSqliteJob($connection, StoredJobPayloads::RELEASES);
        $queue = storedSqliteJobQueue($connection, $this->clock);

        storedSqliteJobWorker($queue, $connection, $this->clock)->work(once: true);
        $this->clock->travel('+19 seconds');
        $early = $queue->pop();
        $this->clock->travel('+1 second');
        $due = $queue->pop();

        expect(StoredJob::$handled)->toBe([StoredJob::RELEASES])
            ->and($early)->toBeNull()
            ->and($due)->toBeInstanceOf(StoredJob::class)
            ->and($due->id)->toBe(StoredJobPayloads::ID);
    });

    it(
        'retries a job stored before the upgrade after its own backoff when it throws',
        function (): void {
            $connection = $this->database->connection;
            seedStoredSqliteJob($connection, StoredJobPayloads::THROWS);
            $queue = storedSqliteJobQueue($connection, $this->clock);

            storedSqliteJobWorker($queue, $connection, $this->clock)->work(once: true);
            $this->clock->travel('+29 seconds');
            $early = $queue->pop();
            $this->clock->travel('+1 second');
            $due = $queue->pop();

            expect(StoredJob::$handled)->toBe([StoredJob::THROWS])
                ->and($early)->toBeNull()
                ->and($due)->toBeInstanceOf(StoredJob::class)
                ->and($due->id)->toBe(StoredJobPayloads::ID)
                ->and($connection->query('SELECT id FROM failed_jobs'))->toBeEmpty();
        },
    );

    it(
        'pushes a failed job stored before the upgrade back to the queue with queue:retry',
        function (): void {
            $connection = $this->database->connection;
            $failedJobs = new DatabaseFailedJobRepository($connection, DatabaseTimezoneConfig::fromName('UTC'));
            $failedJobs->store(new FailedJob(
                StoredJobPayloads::ID,
                'default',
                StoredJobPayloads::THROWS,
                'RuntimeException: Stored job failed',
                $this->clock->now(),
            ));
            $queue = storedSqliteJobQueue($connection, $this->clock);
            $stream = fopen('php://memory', 'r+');

            $exitCode = new RetryCommand($failedJobs, $queue, storedSqliteJobEnvelope())->execute(
                new Input(['marko', 'queue:retry', StoredJobPayloads::ID]),
                new Output($stream),
            );
            /** @var StoredJob $job */
            $job = $queue->pop();

            expect($exitCode)->toBe(0)
                ->and($failedJobs->count())->toBe(0)
                ->and($job)->toBeInstanceOf(StoredJob::class)
                ->and($job->id)->not->toBeEmpty()
                ->and($job->behaviour)->toBe(StoredJob::THROWS)
                ->and($job->timeout)->toBe(45);
        },
    );
});
