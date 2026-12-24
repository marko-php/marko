<?php

declare(strict_types=1);

use Marko\Database\Config\DatabaseTimezoneConfig;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Connection\StatementInterface;
use Marko\Queue\Database\DatabaseFailedJobRepository;
use Marko\Queue\Database\Tests\Fixtures\SqliteConnection;
use Marko\Queue\FailedJob;
use Marko\Queue\FailedJobRepositoryInterface;

class MockConnection implements ConnectionInterface
{
    public array $executedQueries = [];

    public array $executedStatements = [];

    public function __construct(
        private array $queryResults = [],
        private readonly int $executeResult = 0,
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
        $this->executedQueries[] = ['sql' => $sql, 'bindings' => $bindings];

        return array_shift($this->queryResults) ?? [];
    }

    public function execute(
        string $sql,
        array $bindings = [],
    ): int {
        $this->executedStatements[] = ['sql' => $sql, 'bindings' => $bindings];

        return $this->executeResult;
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
}

function createMockConnection(
    array $queryResults = [],
    int $executeResult = 0,
): MockConnection {
    return new MockConnection($queryResults, $executeResult);
}

test('DatabaseFailedJobRepository implements interface', function (): void {
    $connection = createMockConnection();

    $repository = new DatabaseFailedJobRepository($connection, DatabaseTimezoneConfig::fromName('UTC'));

    expect($repository)->toBeInstanceOf(FailedJobRepositoryInterface::class);
});

test('DatabaseFailedJobRepository store saves failed job', function (): void {
    $connection = createMockConnection(executeResult: 1);
    $repository = new DatabaseFailedJobRepository($connection, DatabaseTimezoneConfig::fromName('UTC'));

    $failedJob = new FailedJob(
        'failed-123',
        'default',
        '{"class":"TestJob","data":{}}',
        'RuntimeException: Test error',
        new DateTimeImmutable('2024-01-15 10:30:00'),
    );

    $repository->store($failedJob);

    expect($connection->executedStatements)->toHaveCount(1)
        ->and($connection->executedStatements[0]['sql'])->toContain('INSERT INTO')
        ->and($connection->executedStatements[0]['sql'])->toContain('failed_jobs')
        ->and($connection->executedStatements[0]['bindings'])->toContain('failed-123')
        ->and($connection->executedStatements[0]['bindings'])->toContain('default')
        ->and($connection->executedStatements[0]['bindings'])->toContain('{"class":"TestJob","data":{}}')
        ->and($connection->executedStatements[0]['bindings'])->toContain('RuntimeException: Test error');
});

test('DatabaseFailedJobRepository all retrieves all failed jobs', function (): void {
    $connection = createMockConnection([
        [
            [
                'id' => 'failed-1',
                'queue' => 'default',
                'payload' => '{"class":"Job1"}',
                'exception' => 'Error 1',
                'failed_at' => '2024-01-15 10:30:00',
            ],
            [
                'id' => 'failed-2',
                'queue' => 'emails',
                'payload' => '{"class":"Job2"}',
                'exception' => 'Error 2',
                'failed_at' => '2024-01-15 11:00:00',
            ],
        ],
    ]);
    $repository = new DatabaseFailedJobRepository($connection, DatabaseTimezoneConfig::fromName('UTC'));

    $failedJobs = $repository->all();

    expect($failedJobs)->toHaveCount(2)
        ->and($failedJobs[0])->toBeInstanceOf(FailedJob::class)
        ->and($failedJobs[0]->id)->toBe('failed-1')
        ->and($failedJobs[0]->queue)->toBe('default')
        ->and($failedJobs[1]->id)->toBe('failed-2')
        ->and($failedJobs[1]->queue)->toBe('emails')
        ->and($connection->executedQueries[0]['sql'])->toContain('SELECT')
        ->and($connection->executedQueries[0]['sql'])->toContain('failed_jobs');
});

test('DatabaseFailedJobRepository find retrieves by ID', function (): void {
    $connection = createMockConnection([
        [
            [
                'id' => 'failed-123',
                'queue' => 'default',
                'payload' => '{"class":"TestJob"}',
                'exception' => 'Test error',
                'failed_at' => '2024-01-15 10:30:00',
            ],
        ],
    ]);
    $repository = new DatabaseFailedJobRepository($connection, DatabaseTimezoneConfig::fromName('UTC'));

    $failedJob = $repository->find('failed-123');

    expect($failedJob)->toBeInstanceOf(FailedJob::class)
        ->and($failedJob->id)->toBe('failed-123')
        ->and($failedJob->queue)->toBe('default')
        ->and($connection->executedQueries[0]['sql'])->toContain('WHERE')
        ->and($connection->executedQueries[0]['bindings'])->toBe(['failed-123']);
});

test('DatabaseFailedJobRepository find returns null for non-existent ID', function (): void {
    $connection = createMockConnection([[]]);
    $repository = new DatabaseFailedJobRepository($connection, DatabaseTimezoneConfig::fromName('UTC'));

    $failedJob = $repository->find('non-existent');

    expect($failedJob)->toBeNull();
});

test('DatabaseFailedJobRepository delete removes by ID', function (): void {
    $connection = createMockConnection(executeResult: 1);
    $repository = new DatabaseFailedJobRepository($connection, DatabaseTimezoneConfig::fromName('UTC'));

    $result = $repository->delete('failed-123');

    expect($result)->toBeTrue()
        ->and($connection->executedStatements)->toHaveCount(1)
        ->and($connection->executedStatements[0]['sql'])->toContain('DELETE FROM')
        ->and($connection->executedStatements[0]['sql'])->toContain('failed_jobs')
        ->and($connection->executedStatements[0]['bindings'])->toBe(['failed-123']);
});

test('DatabaseFailedJobRepository delete returns false when ID not found', function (): void {
    $connection = createMockConnection();
    $repository = new DatabaseFailedJobRepository($connection, DatabaseTimezoneConfig::fromName('UTC'));

    $result = $repository->delete('non-existent');

    expect($result)->toBeFalse();
});

test('DatabaseFailedJobRepository clear removes all', function (): void {
    $connection = createMockConnection(executeResult: 5);
    $repository = new DatabaseFailedJobRepository($connection, DatabaseTimezoneConfig::fromName('UTC'));

    $cleared = $repository->clear();

    expect($cleared)->toBe(5)
        ->and($connection->executedStatements)->toHaveCount(1)
        ->and($connection->executedStatements[0]['sql'])->toContain('DELETE FROM')
        ->and($connection->executedStatements[0]['sql'])->toContain('failed_jobs')
        ->and($connection->executedStatements[0]['sql'])->not->toContain('WHERE');
});

test('DatabaseFailedJobRepository count returns total', function (): void {
    $connection = createMockConnection([
        [['count' => 42]],
    ]);
    $repository = new DatabaseFailedJobRepository($connection, DatabaseTimezoneConfig::fromName('UTC'));

    $count = $repository->count();

    expect($count)->toBe(42)
        ->and($connection->executedQueries[0]['sql'])->toContain('SELECT COUNT')
        ->and($connection->executedQueries[0]['sql'])->toContain('failed_jobs');
});

test('DatabaseFailedJobRepository stores exception details', function (): void {
    $connection = createMockConnection(executeResult: 1);
    $repository = new DatabaseFailedJobRepository($connection, DatabaseTimezoneConfig::fromName('UTC'));

    // Create a realistic exception message with stack trace details
    $exceptionMessage = "RuntimeException: Database connection failed\n"
        . "Stack trace:\n"
        . "#0 /app/src/Queue/Worker.php(123): DatabaseQueue->pop()\n"
        . "#1 /app/src/Console/WorkCommand.php(45): Worker->work()\n"
        . "#2 {main}\n"
        . 'Previous: PDOException: SQLSTATE[HY000] [2002] Connection refused';

    $failedJob = new FailedJob(
        'failed-detail-test',
        'critical',
        '{"class":"ImportantJob","data":{"userId":123}}',
        $exceptionMessage,
        new DateTimeImmutable('2024-01-15 14:30:00'),
    );

    $repository->store($failedJob);

    // Verify the exception details were stored correctly
    expect($connection->executedStatements)->toHaveCount(1);

    $bindings = $connection->executedStatements[0]['bindings'];

    // The bindings should contain the full exception message
    expect($bindings)->toContain($exceptionMessage);

    // Verify the exception column is included in the INSERT
    expect($connection->executedStatements[0]['sql'])->toContain('exception');

    // Verify the complete exception is preserved with newlines and stack trace
    $storedExceptionIndex = array_search($exceptionMessage, $bindings);
    expect($storedExceptionIndex)->not->toBeFalse('Exception message should be in bindings')
        ->and($bindings[$storedExceptionIndex])->toContain('Stack trace:')
        ->and($bindings[$storedExceptionIndex])->toContain('DatabaseQueue->pop()')
        ->and($bindings[$storedExceptionIndex])->toContain('Previous:');
});

describe('DatabaseFailedJobRepository database timezone', function (): void {
    it('stores failed_at in the database timezone', function (): void {
        $connection = createMockConnection(executeResult: 1);
        $repository = new DatabaseFailedJobRepository($connection, DatabaseTimezoneConfig::fromName('UTC'));

        $repository->store(new FailedJob(
            'failed-ny',
            'default',
            'payload',
            'RuntimeException: boom',
            new DateTimeImmutable('2026-03-14 11:09:26', new DateTimeZone('America/New_York')),
        ));

        expect($connection->executedStatements[0]['bindings'][4])->toBe('2026-03-14 15:09:26');
    });

    it('reads failed_at back as a time in the database timezone whatever the PHP default timezone', function (): void {
        $connection = createMockConnection([[[
            'id' => 'failed-ny',
            'queue' => 'default',
            'payload' => 'payload',
            'exception' => 'RuntimeException: boom',
            'failed_at' => '2026-03-14 15:09:26',
        ]]]);
        $repository = new DatabaseFailedJobRepository($connection, DatabaseTimezoneConfig::fromName('UTC'));
        $previous = date_default_timezone_get();
        date_default_timezone_set('America/New_York');

        try {
            $failedJob = $repository->find('failed-ny');
        } finally {
            date_default_timezone_set($previous);
        }

        expect($failedJob->failedAt->getTimestamp())
            ->toBe(new DateTimeImmutable('2026-03-14T15:09:26Z')->getTimestamp());
    });

    it('returns the same instant that was stored', function (): void {
        $connection = SqliteConnection::withQueueTables();
        $repository = new DatabaseFailedJobRepository($connection, DatabaseTimezoneConfig::fromName('Asia/Tokyo'));
        $failedAt = new DateTimeImmutable('2026-11-01 01:50:00', new DateTimeZone('America/New_York'));
        $previous = date_default_timezone_get();
        date_default_timezone_set('Europe/London');

        try {
            $repository->store(new FailedJob(
                'failed-round-trip',
                'default',
                'payload',
                'RuntimeException: boom',
                $failedAt,
            ));
            $found = $repository->find('failed-round-trip');
        } finally {
            date_default_timezone_set($previous);
        }

        expect($found->failedAt->getTimestamp())->toBe($failedAt->getTimestamp());
    });
});
