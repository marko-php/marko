<?php

declare(strict_types=1);

use Marko\Core\Container\Container;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Database\Config\DatabaseTimezoneConfig;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Connection\StatementInterface;
use Marko\Database\Connection\TransactionInterface;
use Marko\Database\Exceptions\LockException;
use Marko\Database\PgSql\Query\PgSqlQueryBuilderFactory;
use Marko\Encryption\Config\EncryptionConfig;
use Marko\Queue\Database\DatabaseQueue;
use Marko\Queue\Database\Tests\Fixtures\InMemoryFailedJobRepository;
use Marko\Queue\Database\Tests\Fixtures\SqliteConnection;
use Marko\Queue\Database\Tests\Fixtures\TestFailedJobHandler;
use Marko\Queue\Database\Tests\Fixtures\TestJob;
use Marko\Queue\Database\Tests\Fixtures\TestRetryPolicy;
use Marko\Queue\Exceptions\FailedJobNotStoredException;
use Marko\Queue\Exceptions\SerializationException;
use Marko\Queue\FailedJob;
use Marko\Queue\FailedJobRepositoryInterface;
use Marko\Queue\JobEnvelope;
use Marko\Queue\JobIdGenerator;
use Marko\Queue\QueueInterface;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;
use PHPUnit\Framework\MockObject\Stub;
use Psr\Clock\ClockInterface;
use Time\Duration;

class FixedJobIdGenerator extends JobIdGenerator
{
    public function generate(): string
    {
        return 'fixed-job-id';
    }
}

class UnavailableFailedJobRepository extends InMemoryFailedJobRepository
{
    public function store(
        FailedJob $failedJob,
    ): void {
        throw new RuntimeException('failed_jobs table is gone');
    }
}

/**
 * @param array<string, Duration> $queueRetryAfters
 */
function createTestQueue(
    ConnectionInterface $connection,
    ?JobEnvelope $envelope = null,
    ?Duration $retryAfter = null,
    ClockInterface $clock = new FakeClock('2026-10-05 12:00:00'),
    int $maxAttempts = 3,
    ?FailedJobRepositoryInterface $failedJobRepository = null,
    array $queueRetryAfters = [],
): DatabaseQueue {
    return new DatabaseQueue(
        connection: $connection,
        queryBuilderFactory: new PgSqlQueryBuilderFactory($connection, new Container()),
        jobEnvelope: $envelope ?? createTestEnvelope(),
        failedJobHandler: TestFailedJobHandler::create(
            $failedJobRepository ?? new InMemoryFailedJobRepository(),
            $envelope ?? createTestEnvelope(),
            $clock,
        ),
        clock: $clock,
        databaseTimezoneConfig: DatabaseTimezoneConfig::fromName('UTC'),
        retryPolicy: TestRetryPolicy::create($maxAttempts, $clock),
        retryAfter: $retryAfter,
        queueRetryAfters: $queueRetryAfters,
    );
}

/**
 * @param list<string> $previousKeys
 */
function createTestEnvelope(
    string $key = 'test-hmac-key-for-queue-database',
    array $previousKeys = [],
): JobEnvelope {
    return new JobEnvelope(
        new EncryptionConfig(
            new FakeConfigRepository(['encryption.key' => $key, 'encryption.previous_keys' => $previousKeys]),
        ),
    );
}

/**
 * Make a connection mock behave like a driver connection inside transaction():
 * it reports an open transaction and runs the callback.
 */
function runsTransactions(
    Stub $connection,
): void {
    $connection->method('inTransaction')->willReturn(true);
    $connection->method('transaction')->willReturnCallback(fn (callable $callback): mixed => $callback());
}

test('DatabaseQueue implements QueueInterface', function () {
    $connection = $this->createStub(ConnectionInterface::class);
    $queue = createTestQueue($connection);

    expect($queue)->toBeInstanceOf(QueueInterface::class);
});

test('DatabaseQueue push stores job in database', function () {
    $connection = $this->createMock(ConnectionInterface::class);
    $connection->method('quoteIdentifier')->willReturnCallback(fn (string $name): string => "\"$name\"");

    $connection->expects($this->once())
        ->method('execute')
        ->with(
            $this->stringContains('INSERT INTO "jobs"'),
            $this->callback(function (array $bindings) {
                return isset($bindings['id'])
                    && isset($bindings['queue'])
                    && isset($bindings['payload'])
                    && isset($bindings['attempts'])
                    && isset($bindings['available_at'])
                    && isset($bindings['created_at'])
                    && $bindings['queue'] === 'default'
                    && $bindings['attempts'] === 0;
            }),
        )
        ->willReturn(1);

    $job = new TestJob('test message');

    $queue = createTestQueue($connection);
    $queue->push($job);
});

test('DatabaseQueue push returns job ID', function () {
    $connection = $this->createStub(ConnectionInterface::class);
    $connection->method('execute')->willReturn(1);

    $job = new TestJob('test message');

    $queue = createTestQueue($connection);
    $id = $queue->push($job)->id;

    expect($id)->toBeString()
        ->toMatch('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/')
        ->and($job->id)->toBe($id);
});

test('DatabaseQueue later stores job with future available_at', function () {
    $connection = $this->createMock(ConnectionInterface::class);
    $connection->method('quoteIdentifier')->willReturnCallback(fn (string $name): string => "\"$name\"");

    $capturedBindings = [];
    $connection->expects($this->once())
        ->method('execute')
        ->with(
            $this->stringContains('INSERT INTO "jobs"'),
            $this->callback(function (array $bindings) use (&$capturedBindings) {
                $capturedBindings = $bindings;

                return true;
            }),
        )
        ->willReturn(1);

    $job = new TestJob('delayed job');

    $queue = createTestQueue($connection, clock: new FakeClock('2026-10-05 12:00:00'));
    $id = $queue->later(Duration::fromSeconds(60), $job)->id;

    expect($id)->toBeString()
        ->and($capturedBindings['available_at'])->toBe('2026-10-05 12:01:00')
        ->and($capturedBindings['created_at'])->toBe('2026-10-05 12:00:00');
});

test('DatabaseQueue pop retrieves and reserves next job', function () {
    $envelope = createTestEnvelope();
    $connection = $this->createMockForIntersectionOfInterfaces(
        [ConnectionInterface::class, TransactionInterface::class],
    );
    runsTransactions($connection);

    $job = new TestJob('pop test');
    $wrappedPayload = $envelope->wrap($job->serialize());

    // First query: SELECT to find next available job
    // Second execute: UPDATE to reserve the job
    $connection->expects($this->once())
        ->method('query')
        ->with(
            $this->stringContains('SELECT'),
            $this->callback(function (array $bindings) {
                return $bindings[0] === 'default';
            }),
        )
        ->willReturn([
            [
                'id' => 'job-123',
                'queue' => 'default',
                'payload' => $wrappedPayload,
                'attempts' => 0,
                'reserved_at' => null,
                'available_at' => '2024-01-01 00:00:00',
                'created_at' => '2024-01-01 00:00:00',
            ],
        ]);

    $connection->expects($this->once())
        ->method('execute')
        ->with(
            $this->stringContains('UPDATE'),
            $this->callback(function (array $bindings) {
                return $bindings[0] === '2026-10-05 12:00:00'
                    && $bindings[1] === 'job-123'
                    && count($bindings) === 3;
            }),
        )
        ->willReturn(1);

    $queue = createTestQueue($connection, $envelope);
    $poppedJob = $queue->pop();

    expect($poppedJob)->toBeInstanceOf(TestJob::class)
        ->and($poppedJob->id)->toBe('job-123')
        ->and($poppedJob->attempts)->toBe(0);
});

test('DatabaseQueue pop returns null when empty', function () {
    $connection = $this->createMockForIntersectionOfInterfaces(
        [ConnectionInterface::class, TransactionInterface::class],
    );
    runsTransactions($connection);

    $connection->expects($this->once())
        ->method('query')
        ->willReturn([]);

    $connection->expects($this->never())
        ->method('execute');

    $queue = createTestQueue($connection);
    $result = $queue->pop();

    expect($result)->toBeNull();
});

test('DatabaseQueue size returns pending job count', function () {
    $connection = $this->createMock(ConnectionInterface::class);

    $connection->expects($this->once())
        ->method('query')
        ->with(
            $this->stringContains('COUNT'),
            $this->callback(function (array $bindings) {
                return isset($bindings['queue'])
                    && $bindings['queue'] === 'default';
            }),
        )
        ->willReturn([['count' => 5]]);

    $queue = createTestQueue($connection);
    $size = $queue->size();

    expect($size)->toBe(5);
});

test('DatabaseQueue clear removes all jobs', function () {
    $connection = $this->createMock(ConnectionInterface::class);

    $connection->expects($this->once())
        ->method('execute')
        ->with(
            $this->stringContains('DELETE'),
            $this->callback(function (array $bindings) {
                return isset($bindings['queue'])
                    && $bindings['queue'] === 'default';
            }),
        )
        ->willReturn(10);

    $queue = createTestQueue($connection);
    $cleared = $queue->clear();

    expect($cleared)->toBe(10);
});

test('DatabaseQueue delete removes specific job', function () {
    $connection = $this->createMock(ConnectionInterface::class);

    $connection->expects($this->once())
        ->method('execute')
        ->with(
            $this->stringContains('DELETE'),
            $this->callback(function (array $bindings) {
                return isset($bindings['id'])
                    && $bindings['id'] === 'job-123';
            }),
        )
        ->willReturn(1);

    $queue = createTestQueue($connection);
    $deleted = $queue->delete('job-123');

    expect($deleted)->toBeTrue();
});

test('DatabaseQueue delete returns false when job not found', function () {
    $connection = $this->createMock(ConnectionInterface::class);

    $connection->expects($this->once())
        ->method('execute')
        ->willReturn(0);

    $queue = createTestQueue($connection);
    $deleted = $queue->delete('nonexistent-job');

    expect($deleted)->toBeFalse();
});

test('DatabaseQueue release updates job availability', function () {
    $connection = $this->createMock(ConnectionInterface::class);

    $capturedBindings = [];
    $connection->expects($this->once())
        ->method('execute')
        ->with(
            $this->stringContains('UPDATE'),
            $this->callback(function (array $bindings) use (&$capturedBindings) {
                $capturedBindings = $bindings;

                return array_key_exists('id', $bindings)
                    && array_key_exists('reserved_at', $bindings)
                    && array_key_exists('available_at', $bindings)
                    && $bindings['id'] === 'job-123'
                    && $bindings['reserved_at'] === null;
            }),
        )
        ->willReturn(1);

    $job = new TestJob();
    $job->setId('job-123');

    $queue = createTestQueue($connection, clock: new FakeClock('2026-10-05 12:00:00'));
    $released = $queue->release($job, Duration::fromSeconds(30));

    expect($released)->toBeTrue()
        ->and($capturedBindings['available_at'])->toBe('2026-10-05 12:00:30');
});

test('DatabaseQueue release with zero delay makes job immediately available', function () {
    $connection = $this->createMock(ConnectionInterface::class);

    $capturedBindings = [];
    $connection->expects($this->once())
        ->method('execute')
        ->with(
            $this->stringContains('UPDATE'),
            $this->callback(function (array $bindings) use (&$capturedBindings) {
                $capturedBindings = $bindings;

                return true;
            }),
        )
        ->willReturn(1);

    $job = new TestJob();
    $job->setId('job-123');

    $queue = createTestQueue($connection, clock: new FakeClock('2026-10-05 12:00:00'));
    $released = $queue->release($job);

    expect($released)->toBeTrue()
        ->and($capturedBindings['available_at'])->toBe('2026-10-05 12:00:00');
});

test('DatabaseQueue release returns false when job not found', function () {
    $connection = $this->createMock(ConnectionInterface::class);

    $connection->expects($this->once())
        ->method('execute')
        ->willReturn(0);

    $job = new TestJob();
    $job->setId('nonexistent-job');

    $queue = createTestQueue($connection);
    $released = $queue->release($job);

    expect($released)->toBeFalse();
});

test('DatabaseQueue release returns false for a job that was never queued', function () {
    $connection = $this->createMock(ConnectionInterface::class);

    $connection->expects($this->never())
        ->method('execute');

    $queue = createTestQueue($connection);

    expect($queue->release(new TestJob()))->toBeFalse();
});

test('DatabaseQueue uses transactions for pop', function () {
    $envelope = createTestEnvelope();
    $job = new TestJob('transaction test');
    $wrappedPayload = $envelope->wrap($job->serialize());

    $transactionCalls = [];

    // Create a mock that implements both interfaces
    $connection = new class ($wrappedPayload, $transactionCalls) implements ConnectionInterface, TransactionInterface
    {
        private bool $inTransaction = false;

        public function __construct(
            private readonly string $serializedJob,
            /** @noinspection PhpPropertyOnlyWrittenInspection - Reference property tracks calls in external variable */
            private array &$transactionCalls,
        ) {}

        public function connect(): void {}

        public function disconnect(): void {}

        public function isConnected(): bool
        {
            return true;
        }

        public function query(
            string $sql,
            array $bindings = [],
        ): array {
            $this->transactionCalls[] = ['operation' => 'query', 'inTransaction' => $this->inTransaction];

            return [
                [
                    'id' => 'job-tx-123',
                    'queue' => 'default',
                    'payload' => $this->serializedJob,
                    'attempts' => 0,
                    'reserved_at' => null,
                    'available_at' => '2024-01-01 00:00:00',
                    'created_at' => '2024-01-01 00:00:00',
                ],
            ];
        }

        public function execute(
            string $sql,
            array $bindings = [],
        ): int {
            $this->transactionCalls[] = ['operation' => 'execute', 'inTransaction' => $this->inTransaction];

            return 1;
        }

        public function prepare(
            string $sql,
        ): StatementInterface {
            throw new RuntimeException('Not implemented');
        }

        public function lastInsertId(): int
        {
            return 1;
        }

        public function driverName(): string
        {
            return 'sqlite';
        }

        public function supportsReturning(): bool
        {
            return false;
        }

        public function quoteIdentifier(
            string $identifier,
        ): string {
            return '"' . str_replace('"', '""', $identifier) . '"';
        }

        public function beginTransaction(): void
        {
            $this->transactionCalls[] = ['operation' => 'beginTransaction'];
            $this->inTransaction = true;
        }

        public function commit(): void
        {
            $this->transactionCalls[] = ['operation' => 'commit'];
            $this->inTransaction = false;
        }

        public function rollback(): void
        {
            $this->transactionCalls[] = ['operation' => 'rollback'];
            $this->inTransaction = false;
        }

        public function inTransaction(): bool
        {
            return $this->inTransaction;
        }

        public function transaction(
            callable $callback,
            int $attempts = 1,
            int|Closure|null $backoff = null,
        ): mixed {
            $this->beginTransaction();
            try {
                $result = $callback();
                $this->commit();

                return $result;
            } catch (Throwable $e) {
                $this->rollback();
                throw $e;
            }
        }

        public function transactionLevel(): int
        {
            return 0;
        }

        public function afterCommit(callable $callback): void {}

        public function afterRollback(callable $callback): void {}
    };

    $queue = createTestQueue($connection, $envelope);
    $poppedJob = $queue->pop();

    expect($poppedJob)->not->toBeNull();

    // Verify transaction was used: beginTransaction, then query+execute inside transaction, then commit
    $operations = array_column($transactionCalls, 'operation');
    expect($operations)
        ->toContain('beginTransaction')
        ->toContain('commit');

    // Verify query and execute happened inside the transaction
    $queryCall = array_filter($transactionCalls, fn ($c) => ($c['operation'] ?? '') === 'query');
    $executeCall = array_filter($transactionCalls, fn ($c) => ($c['operation'] ?? '') === 'execute');

    expect(array_first($queryCall)['inTransaction'])->toBeTrue('Query should happen inside transaction')
        ->and(array_first($executeCall)['inTransaction'])->toBeTrue('Execute should happen inside transaction');
});

test('DatabaseQueue respects available_at for delayed jobs', function () {
    $envelope = createTestEnvelope();
    $connection = $this->createMockForIntersectionOfInterfaces(
        [ConnectionInterface::class, TransactionInterface::class],
    );
    runsTransactions($connection);

    $job = new TestJob('delayed job test');
    $wrappedPayload = $envelope->wrap($job->serialize());

    $pastTime = '2026-10-05 11:59:00';

    // Capture the query bindings to verify the available_at condition
    $capturedQuery = [];
    $connection->expects($this->once())
        ->method('query')
        ->with(
            $this->callback(function (string $sql) use (&$capturedQuery) {
                $capturedQuery['sql'] = $sql;

                // Must filter by available_at <= now to exclude delayed jobs
                return str_contains($sql, '"available_at" <= ?');
            }),
            $this->callback(function (array $bindings) use (&$capturedQuery) {
                $capturedQuery['bindings'] = $bindings;

                // Must bind the clock's current time to compare against available_at
                return in_array('2026-10-05 12:00:00', $bindings, true);
            }),
        )
        ->willReturn([
            [
                'id' => 'available-job',
                'queue' => 'default',
                'payload' => $wrappedPayload,
                'attempts' => 0,
                'reserved_at' => null,
                'available_at' => $pastTime,
                'created_at' => $pastTime,
            ],
        ]);

    $connection->method('execute')->willReturn(1);

    $queue = createTestQueue($connection, $envelope);
    $poppedJob = $queue->pop();

    // The available job is popped, and the SQL query filters by available_at
    expect($poppedJob)->not->toBeNull()
        ->and($poppedJob->id)->toBe('available-job')
        ->and($capturedQuery['sql'])->toContain('"available_at" <= ?')
        ->and($capturedQuery['bindings'])->toHaveCount(3);
});

test('it verifies the envelope before unserializing in DatabaseQueue::pop()', function (): void {
    $envelope = createTestEnvelope();
    $connection = $this->createStubForIntersectionOfInterfaces(
        [ConnectionInterface::class, TransactionInterface::class],
    );
    runsTransactions($connection);

    $job = new TestJob('envelope verify test');
    $wrappedPayload = $envelope->wrap($job->serialize());

    $connection->method('query')->willReturn([
        [
            'id' => 'job-envelope-test',
            'queue' => 'default',
            'payload' => $wrappedPayload,
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => '2024-01-01 00:00:00',
            'created_at' => '2024-01-01 00:00:00',
        ],
    ]);
    $connection->method('execute')->willReturn(1);

    $queue = createTestQueue($connection, $envelope);

    /** @var TestJob $popped */
    $popped = $queue->pop();

    expect($popped)->toBeInstanceOf(TestJob::class)
        ->and($popped->message)->toBe('envelope verify test');
});

/**
 * Push job A, then job B a second later, on a SQLite-backed queue and overwrite A's stored payload.
 *
 * @return array{connection: SqliteConnection, queue: DatabaseQueue, clock: FakeClock, failedJobs: InMemoryFailedJobRepository, idA: string, idB: string}
 */
function queueWithPoisonedFirstJob(
    string $poisonedPayload,
    InMemoryFailedJobRepository $failedJobs = new InMemoryFailedJobRepository(),
): array {
    $connection = SqliteConnection::withQueueTables();
    $clock = new FakeClock('2026-10-05 12:00:00');
    $queue = createTestQueue($connection, clock: $clock, failedJobRepository: $failedJobs);

    $idA = $queue->push(new TestJob('A'))->id;
    $clock->travel('+1 second');
    $idB = $queue->push(new TestJob('B'))->id;
    $connection->execute(
        'UPDATE jobs SET payload = :payload WHERE id = :id',
        ['payload' => $poisonedPayload, 'id' => $idA],
    );

    return [
        'connection' => $connection,
        'queue' => $queue,
        'clock' => $clock,
        'failedJobs' => $failedJobs,
        'idA' => $idA,
        'idB' => $idB,
    ];
}

function tamperedPayload(): string
{
    // A valid-looking HMAC prefix with a body that would instantiate a class if it were ever unserialized
    return str_repeat('a', 64) . '.O:8:"EvilJob":0:{}';
}

describe('DatabaseQueue payloads that cannot be decoded', function (): void {
    it('pops the next job when the first payload cannot be verified on the database queue', function (): void {
        ['queue' => $queue, 'idB' => $idB] = queueWithPoisonedFirstJob(tamperedPayload());

        $popped = $queue->pop();

        expect($popped)->toBeInstanceOf(TestJob::class)
            ->and($popped->id)->toBe($idB);
    })->issue(419);

    it('records an unverifiable database queue payload as a failed job and removes its row', function (): void {
        [
            'connection' => $connection,
            'queue' => $queue,
            'failedJobs' => $failedJobs,
            'idA' => $idA,
        ] = queueWithPoisonedFirstJob(tamperedPayload());

        $queue->pop();

        expect($failedJobs->find($idA)?->queue)->toBe('default')
            ->and($connection->query('SELECT id FROM jobs WHERE id = :id', ['id' => $idA]))->toBeEmpty();
    })->issue(419);

    it('records a verified database queue payload that is not a job as a failed job', function (): void {
        [
            'queue' => $queue,
            'failedJobs' => $failedJobs,
            'idA' => $idA,
            'idB' => $idB,
        ] = queueWithPoisonedFirstJob(createTestEnvelope()->wrap(serialize(['not' => 'a job'])));

        $popped = $queue->pop();

        expect($popped?->id)->toBe($idB)
            ->and($failedJobs->find($idA)?->exception)
            ->toContain('the payload is not a serialized JobInterface (got array)');
    })->issue(419);

    it('leaves an unverifiable payload reserved when the failed job cannot be stored', function (): void {
        [
            'connection' => $connection,
            'queue' => $queue,
            'idA' => $idA,
        ] = queueWithPoisonedFirstJob(tamperedPayload(), new UnavailableFailedJobRepository());

        expect(fn () => $queue->pop())->toThrow(FailedJobNotStoredException::class);

        $row = $connection->query('SELECT reserved_at FROM jobs WHERE id = :id', ['id' => $idA]);

        expect($row)->toHaveCount(1)
            ->and($row[0]['reserved_at'])->not->toBeNull();
    })->issue(419);

    it(
        'still throws when no signing key is configured, without reserving or failing the job',
        function (): void {
            $connection = SqliteConnection::withQueueTables();
            $failedJobs = new InMemoryFailedJobRepository();
            $id = createTestQueue($connection)->push(new TestJob('A'))->id;
            $keylessQueue = createTestQueue($connection, createTestEnvelope(''), failedJobRepository: $failedJobs);

            expect(fn () => $keylessQueue->pop())->toThrow(SerializationException::class);

            $row = $connection->query('SELECT reserved_at, attempts FROM jobs WHERE id = :id', ['id' => $id]);

            expect($row)->toHaveCount(1)
                ->and($row[0]['reserved_at'])->toBeNull()
                ->and((int) $row[0]['attempts'])->toBe(0)
                ->and($failedJobs->count())->toBe(0);
        },
    )->issue(419);

    it('keeps a waiting job when a previous key is malformed', function (): void {
        $connection = SqliteConnection::withQueueTables();
        $failedJobs = new InMemoryFailedJobRepository();
        $id = createTestQueue($connection)->push(new TestJob('A'))->id;
        $queue = createTestQueue(
            $connection,
            createTestEnvelope(base64_encode(str_repeat('n', 32)), ['not*base64']),
            failedJobRepository: $failedJobs,
        );

        expect(fn () => $queue->pop())->toThrow(SerializationException::class, 'Malformed previous encryption key');

        $row = $connection->query('SELECT reserved_at, attempts FROM jobs WHERE id = :id', ['id' => $id]);

        expect($row)->toHaveCount(1)
            ->and($row[0]['reserved_at'])->toBeNull()
            ->and((int) $row[0]['attempts'])->toBe(0)
            ->and($failedJobs->count())->toBe(0);
    });
});

it('runs a job queued before a key rotation', function (): void {
    $oldKey = base64_encode(str_repeat('o', 32));
    $newKey = base64_encode(str_repeat('n', 32));
    $connection = SqliteConnection::withQueueTables();
    createTestQueue($connection, createTestEnvelope($oldKey))->push(new TestJob('queued before'));
    $rotatedQueue = createTestQueue($connection, createTestEnvelope($newKey, [$oldKey]));

    /** @var TestJob $popped */
    $popped = $rotatedQueue->pop();

    expect($popped)->toBeInstanceOf(TestJob::class)
        ->and($popped->message)->toBe('queued before');
});

it(
    'counts exactly one attempt per execution (popping then processing a job once yields attempts == 1, not 2)',
    function (): void {
        $envelope = createTestEnvelope();
        $connection = $this->createStubForIntersectionOfInterfaces(
            [ConnectionInterface::class, TransactionInterface::class],
        );
        runsTransactions($connection);

        $job = new TestJob('attempt count test');
        $wrappedPayload = $envelope->wrap($job->serialize());

        $connection->method('query')->willReturn([
            [
                'id' => 'job-attempt',
                'queue' => 'default',
                'payload' => $wrappedPayload,
                'attempts' => 0,
                'reserved_at' => null,
                'available_at' => '2024-01-01 00:00:00',
                'created_at' => '2024-01-01 00:00:00',
            ],
        ]);
        $connection->method('execute')->willReturn(1);

        $queue = createTestQueue($connection, $envelope);

        /** @var TestJob $poppedJob */
        $poppedJob = $queue->pop();

        // After pop: attempts must be 0 (DB no longer increments)
        expect($poppedJob)->toBeInstanceOf(TestJob::class)
            ->and($poppedJob->attempts)->toBe(0);

        // Worker calls incrementAttempts() once
        $poppedJob->incrementAttempts();

        // After one Worker execution: exactly 1 attempt
        expect($poppedJob->attempts)->toBe(1);
    },
);

it('does not reclaim a job whose reservation is within the retry_after window', function (): void {
    $connection = SqliteConnection::withQueueTables();
    $clock = new FakeClock('2026-10-05 12:00:00');
    $queue = createTestQueue($connection, retryAfter: Duration::fromSeconds(90), clock: $clock);
    $queue->push(new TestJob('recent reservation'));
    $queue->pop();
    $clock->travel('+89 seconds');

    expect($queue->pop())->toBeNull();
});

it(
    'reclaims a job whose reservation is older than queue.retry_after and makes it available to pop() again',
    function (): void {
        $connection = SqliteConnection::withQueueTables();
        $clock = new FakeClock('2026-10-05 12:00:00');
        $queue = createTestQueue($connection, retryAfter: Duration::fromSeconds(90), clock: $clock);
        $id = $queue->push(new TestJob('reclaim test'))->id;
        $queue->pop();
        $clock->travel('+91 seconds');

        expect($queue->pop()?->id)->toBe($id);
    },
);

it('reclaims a job on a queue with its own retry_after only once that window passes', function (): void {
    $connection = SqliteConnection::withQueueTables();
    $clock = new FakeClock('2026-10-05 12:00:00');
    $queue = createTestQueue(
        $connection,
        retryAfter: Duration::fromSeconds(90),
        clock: $clock,
        queueRetryAfters: ['engine' => Duration::fromSeconds(3900)],
    );
    $engineId = $queue->push(new TestJob('render'), 'engine')->id;
    $defaultId = $queue->push(new TestJob('mail'))->id;
    $queue->pop('engine');
    $queue->pop();
    $clock->travel('+91 seconds');

    $defaultReclaimed = $queue->pop()?->id;
    $engineWithinWindow = $queue->pop('engine');
    $clock->travel('+3810 seconds');

    expect($defaultReclaimed)->toBe($defaultId)
        ->and($engineWithinWindow)->toBeNull()
        ->and($queue->pop('engine')?->id)->toBe($engineId);
});

it('selects the next job with FOR UPDATE SKIP LOCKED', function (): void {
    $connection = SqliteConnection::withQueueTables();
    $queue = createTestQueue($connection);
    $queue->push(new TestJob('locked select'));

    $queue->pop();

    expect($connection->lockClauses)->toBe(['FOR UPDATE SKIP LOCKED']);
});

it('fails loudly when popping on a connection without transactions', function (): void {
    $connection = $this->createStub(ConnectionInterface::class);
    $queue = createTestQueue($connection);

    expect(fn () => $queue->pop())->toThrow(LockException::class);
});

it('issues the reserve UPDATE with a reserved_at IS NULL guard', function (): void {
    $envelope = createTestEnvelope();
    $connection = $this->createMockForIntersectionOfInterfaces(
        [ConnectionInterface::class, TransactionInterface::class],
    );
    runsTransactions($connection);

    $job = new TestJob('guard test');
    $wrappedPayload = $envelope->wrap($job->serialize());

    $connection->method('query')->willReturn([
        [
            'id' => 'job-guard',
            'queue' => 'default',
            'payload' => $wrappedPayload,
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => '2024-01-01 00:00:00',
            'created_at' => '2024-01-01 00:00:00',
        ],
    ]);

    $capturedSql = '';
    $connection->expects($this->once())
        ->method('execute')
        ->with(
            $this->callback(function (string $sql) use (&$capturedSql): bool {
                $capturedSql = $sql;

                return true;
            }),
            $this->anything(),
        )
        ->willReturn(1);

    $queue = createTestQueue($connection, $envelope);
    $queue->pop();

    expect($capturedSql)->toContain('reserved_at IS NULL');
});

it(
    'reserves a job atomically so a second concurrent pop() of the same queue does not return the already-reserved job (affected-rows guard returns null on race loss)',
    function (): void {
        $envelope = createTestEnvelope();
        $connection = $this->createStubForIntersectionOfInterfaces(
            [ConnectionInterface::class, TransactionInterface::class],
        );
        runsTransactions($connection);

        $job = new TestJob('atomic test');
        $wrappedPayload = $envelope->wrap($job->serialize());

        $connection->method('query')->willReturn([
            [
                'id' => 'job-atomic',
                'queue' => 'default',
                'payload' => $wrappedPayload,
                'attempts' => 0,
                'reserved_at' => null,
                'available_at' => '2024-01-01 00:00:00',
                'created_at' => '2024-01-01 00:00:00',
            ],
        ]);

        // Simulate race loss: UPDATE affects 0 rows (another worker reserved it first)
        $connection->method('execute')->willReturn(0);

        $queue = createTestQueue($connection, $envelope);
        $result = $queue->pop();

        expect($result)->toBeNull();
    },
);

test('it round-trips a legitimate job through DatabaseQueue push and pop', function (): void {
    $queue = createTestQueue(SqliteConnection::withQueueTables());

    $job = new TestJob('round-trip message');
    $pushedId = $queue->push($job)->id;

    /** @var TestJob $poppedJob */
    $poppedJob = $queue->pop();

    expect($poppedJob)->toBeInstanceOf(TestJob::class)
        ->and($poppedJob->message)->toBe('round-trip message')
        ->and($poppedJob->id)->toBe($pushedId);
});

describe('DatabaseQueue clock', function (): void {
    it('stores available_at and created_at from the injected clock', function (): void {
        $connection = SqliteConnection::withQueueTables();
        $queue = createTestQueue($connection, clock: new FakeClock('2026-10-05 12:00:00'));

        $id = $queue->later(Duration::fromSeconds(120), new TestJob('timed'))->id;
        $row = $connection->query('SELECT available_at, created_at FROM jobs WHERE id = :id', ['id' => $id])[0];

        expect($row['available_at'])->toBe('2026-10-05 12:02:00')
            ->and($row['created_at'])->toBe('2026-10-05 12:00:00');
    });

    it('does not pop a delayed job until the clock reaches its available time', function (): void {
        $connection = SqliteConnection::withQueueTables();
        $clock = new FakeClock('2026-10-05 12:00:00');
        $queue = createTestQueue($connection, clock: $clock);
        $id = $queue->later(Duration::fromSeconds(60), new TestJob('delayed'))->id;

        $clock->travel('+59 seconds');
        $beforeAvailable = $queue->pop();
        $clock->travel('+1 second');
        $onceAvailable = $queue->pop();

        expect($beforeAvailable)->toBeNull()
            ->and($onceAvailable?->id)->toBe($id);
    });

    it('reclaims a reserved job once the clock reaches retry_after', function (): void {
        $connection = SqliteConnection::withQueueTables();
        $clock = new FakeClock('2026-10-05 12:00:00');
        $queue = createTestQueue($connection, retryAfter: Duration::fromSeconds(30), clock: $clock);
        $id = $queue->push(new TestJob('stuck'))->id;
        $queue->pop();

        $clock->travel('+29 seconds');
        $withinWindow = $queue->pop();
        $clock->travel('+1 second');
        $afterWindow = $queue->pop();

        expect($withinWindow)->toBeNull()
            ->and($afterWindow?->id)->toBe($id);
    });

    it('counts only jobs available at the clock time in size', function (): void {
        $connection = SqliteConnection::withQueueTables();
        $clock = new FakeClock('2026-10-05 12:00:00');
        $queue = createTestQueue($connection, clock: $clock);
        $queue->push(new TestJob('now'));
        $queue->later(Duration::fromSeconds(300), new TestJob('later'));

        $sizeNow = $queue->size();
        $clock->travel('+5 minutes');

        expect($sizeNow)->toBe(1)
            ->and($queue->size())->toBe(2);
    });

    it('schedules a released job relative to the injected clock', function (): void {
        $connection = SqliteConnection::withQueueTables();
        $clock = new FakeClock('2026-10-05 12:00:00');
        $queue = createTestQueue($connection, clock: $clock);
        $id = $queue->push(new TestJob('retry me'))->id;
        $job = $queue->pop();
        $clock->travel('+10 seconds');

        $queue->release($job, Duration::fromSeconds(45));
        $row = $connection->query('SELECT available_at, reserved_at FROM jobs WHERE id = :id', ['id' => $id])[0];

        expect($row['available_at'])->toBe('2026-10-05 12:00:55')
            ->and($row['reserved_at'])->toBeNull();
    });

    it('stamps failedAt from the injected clock when a reclaimed job exhausts its attempts', function (): void {
        $connection = SqliteConnection::withQueueTables();
        $clock = new FakeClock('2026-10-05 12:00:00');
        $failed = new InMemoryFailedJobRepository();
        $queue = createTestQueue(
            $connection,
            retryAfter: Duration::fromSeconds(30),
            clock: $clock,
            maxAttempts: 1,
            failedJobRepository: $failed,
        );
        $id = $queue->push(new TestJob('crashes its worker'))->id;
        $queue->pop();
        $clock->travel('+31 seconds');

        expect($queue->pop())->toBeNull()
            ->and($failed->find($id)?->failedAt)->toEqual(new DateTimeImmutable('2026-10-05 12:00:31'));
    });
});

describe('DatabaseQueue durations', function (): void {
    it('makes a job pushed later available once the delay Duration has passed', function (): void {
        $connection = SqliteConnection::withQueueTables();
        $clock = new FakeClock('2026-10-05 12:00:00');
        $queue = createTestQueue($connection, clock: $clock);
        $id = $queue->later(Duration::fromSeconds(90), new TestJob('delayed'))->id;

        $clock->travel('+89 seconds');
        $beforeDelay = $queue->pop();
        $clock->travel('+1 second');
        $afterDelay = $queue->pop();

        expect($beforeDelay)->toBeNull()
            ->and($afterDelay?->id)->toBe($id);
    });

    it('does not hand out a job with a sub-second delay before that delay has passed', function (): void {
        $connection = SqliteConnection::withQueueTables();
        $clock = new FakeClock('2026-10-05 12:00:00');
        $queue = createTestQueue($connection, clock: $clock);
        $id = $queue->later(Duration::fromMilliseconds(500), new TestJob('sub-second'))->id;

        $atPush = $queue->pop();
        $clock->travel('+1 second');

        expect($atPush)->toBeNull()
            ->and($queue->pop()?->id)->toBe($id);
    });

    it('makes a released job available again after the release Duration', function (): void {
        $connection = SqliteConnection::withQueueTables();
        $clock = new FakeClock('2026-10-05 12:00:00');
        $queue = createTestQueue($connection, clock: $clock);
        $id = $queue->push(new TestJob('release me'))->id;
        $job = $queue->pop();

        $queue->release($job, Duration::fromSeconds(20));
        $clock->travel('+19 seconds');
        $beforeDelay = $queue->pop();
        $clock->travel('+1 second');

        expect($beforeDelay)->toBeNull()
            ->and($queue->pop()?->id)->toBe($id);
    });

    it('reclaims a reserved job once the retry-after Duration has passed', function (): void {
        $connection = SqliteConnection::withQueueTables();
        $clock = new FakeClock('2026-10-05 12:00:00');
        $queue = createTestQueue($connection, retryAfter: Duration::fromSeconds(45), clock: $clock);
        $id = $queue->push(new TestJob('stuck'))->id;
        $queue->pop();

        $clock->travel('+44 seconds');
        $withinWindow = $queue->pop();
        $clock->travel('+1 second');

        expect($withinWindow)->toBeNull()
            ->and($queue->pop()?->id)->toBe($id);
    });

    it('uses a queue\'s own retry-after Duration in place of the default', function (): void {
        $connection = SqliteConnection::withQueueTables();
        $clock = new FakeClock('2026-10-05 12:00:00');
        $queue = createTestQueue(
            $connection,
            retryAfter: Duration::fromSeconds(30),
            clock: $clock,
            queueRetryAfters: ['engine' => Duration::fromMinutes(10)],
        );
        $engineId = $queue->push(new TestJob('render'), 'engine')->id;
        $queue->pop('engine');

        $clock->travel('+599 seconds');
        $withinOwnWindow = $queue->pop('engine');
        $clock->travel('+1 second');

        expect($withinOwnWindow)->toBeNull()
            ->and($queue->pop('engine')?->id)->toBe($engineId);
    });

    it('throws InvalidDurationException for a negative delay', function (): void {
        $connection = SqliteConnection::withQueueTables();
        $queue = createTestQueue($connection);

        $queue->later(Duration::fromSeconds(5)->negate(), new TestJob('negative'));
    })->throws(InvalidDurationException::class);
});

test('it gives a pushed job the id from the injected JobIdGenerator', function (): void {
    $connection = SqliteConnection::withQueueTables();
    $clock = new FakeClock('2026-10-05 12:00:00');
    $queue = new DatabaseQueue(
        connection: $connection,
        jobEnvelope: createTestEnvelope(),
        failedJobHandler: TestFailedJobHandler::create(
            new InMemoryFailedJobRepository(),
            createTestEnvelope(),
            $clock,
        ),
        queryBuilderFactory: new PgSqlQueryBuilderFactory($connection, new Container()),
        clock: $clock,
        databaseTimezoneConfig: DatabaseTimezoneConfig::fromName('UTC'),
        retryPolicy: TestRetryPolicy::create(3, $clock),
        jobIdGenerator: new FixedJobIdGenerator(),
    );

    expect($queue->push(new TestJob())->id)->toBe('fixed-job-id')
        ->and($queue->pop()?->id)->toBe('fixed-job-id');
});
