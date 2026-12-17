<?php

declare(strict_types=1);

namespace Marko\Database\Tests\Repository;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Marko\Core\Container\Container;
use Marko\Core\Event\Event;
use Marko\Core\Event\EventDispatcherInterface;
use Marko\Database\Attributes\Cast;
use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Encrypted;
use Marko\Database\Attributes\Table;
use Marko\Database\Attributes\Timestamps;
use Marko\Database\Connection\PrimaryReadInterface;
use Marko\Database\Entity\Cast\CastInterface;
use Marko\Database\Entity\Cast\CastResolver;
use Marko\Database\Entity\Entity;
use Marko\Database\Entity\EntityHydrator;
use Marko\Database\Entity\EntityMetadataFactory;
use Marko\Database\Entity\PropertyMetadata;
use Marko\Database\Events\EntityUpdated;
use Marko\Database\Events\EntityUpdating;
use Marko\Database\Exceptions\EntityException;
use Marko\Database\Exceptions\RepositoryException;
use Marko\Database\Repository\Repository;
use Marko\Database\Tests\Entity\Cast\Fixtures\RecordingSqliteConnection;
use Marko\Encryption\Contracts\EncryptorInterface;
use Marko\Testing\Fake\FakeEncryptor;
use ReflectionProperty;

enum SaveIfStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Done = 'done';
}

class SaveIfBlankToNullCast implements CastInterface
{
    public function toPhp(
        mixed $value,
        PropertyMetadata $meta,
    ): mixed {
        return $value;
    }

    public function toDatabase(
        mixed $value,
        PropertyMetadata $meta,
    ): mixed {
        return $value === '' ? null : $value;
    }
}

#[Table('save_if_jobs')]
class SaveIfJob extends Entity
{
    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(length: 20)]
    public SaveIfStatus $status = SaveIfStatus::Queued;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(length: 20)]
    public ?string $claimedBy = null;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(length: 20)]
    #[Cast(SaveIfBlankToNullCast::class)]
    public ?string $note = null;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(length: 100)]
    #[Encrypted]
    public ?string $secret = null;
}

/**
 * @extends Repository<SaveIfJob>
 */
class SaveIfJobRepository extends Repository
{
    protected const string ENTITY_CLASS = SaveIfJob::class;
}

#[Table('save_if_tasks')]
#[Timestamps]
class SaveIfTask extends Entity
{
    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(length: 20)]
    public SaveIfStatus $status = SaveIfStatus::Queued;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(length: 20)]
    public ?string $claimedBy = null;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column]
    public ?DateTimeImmutable $startedAt = null;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column]
    public DateTimeImmutable $createdAt;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column]
    public DateTimeImmutable $updatedAt;
}

/** A companion: its column memo lives in the table of SaveIfTask. */
#[Table(extends: SaveIfTask::class)]
class SaveIfTaskMemo extends Entity
{
    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(length: 100)]
    public ?string $memo = null;
}

/**
 * @extends Repository<SaveIfTask>
 */
class SaveIfTaskRepository extends Repository
{
    protected const string ENTITY_CLASS = SaveIfTask::class;

    protected function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-10-05 12:00:00', new DateTimeZone('UTC'));
    }
}

#[Table('save_if_counters')]
class SaveIfCounter extends Entity
{
    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column]
    public int $attempts = 0;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column]
    public bool $paused = false;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(length: 20)]
    public string $label = '';
}

/**
 * @extends Repository<SaveIfCounter>
 */
class SaveIfCounterRepository extends Repository
{
    protected const string ENTITY_CLASS = SaveIfCounter::class;
}

/**
 * A connection that reports another driver and records each SELECT with whether it ran on the primary.
 * The SQLite behind it never sees a locking clause or the null-safe `<=>` (it reads `IS`). With
 * $reportsNoRows an UPDATE reports 0 rows, as MySQL does for a row that already holds the new values.
 */
class SaveIfServerConnection extends RecordingSqliteConnection implements PrimaryReadInterface
{
    /** @var list<array{sql: string, bindings: array<int, mixed>, onPrimary: bool}> */
    public array $queries = [];

    public bool $reportsNoRows = false;

    private bool $onPrimary = false;

    public function __construct(
        private readonly string $driver,
    ) {
        parent::__construct();
    }

    public function query(
        string $sql,
        array $bindings = [],
    ): array {
        $this->queries[] = ['sql' => $sql, 'bindings' => $bindings, 'onPrimary' => $this->onPrimary];

        return parent::query(str_replace([' FOR UPDATE', ' <=> '], ['', ' IS '], $sql), $bindings);
    }

    public function execute(
        string $sql,
        array $bindings = [],
    ): int {
        $affected = parent::execute($sql, $bindings);

        return $this->reportsNoRows
            ? 0
            : $affected;
    }

    public function onPrimary(
        callable $callback,
    ): mixed {
        $this->onPrimary = true;

        try {
            return $callback();
        } finally {
            $this->onPrimary = false;
        }
    }

    public function driverName(): string
    {
        return $this->driver;
    }
}

class SaveIfEvents implements EventDispatcherInterface
{
    /** @var list<Event> */
    public array $dispatched = [];

    /** @var (Closure(Event): void)|null */
    public ?Closure $observer = null;

    public function dispatch(
        Event $event,
    ): void {
        $this->dispatched[] = $event;

        if ($this->observer !== null) {
            ($this->observer)($event);
        }
    }

    /**
     * @return list<class-string<Event>>
     */
    public function names(): array
    {
        return array_map(
            fn (Event $event): string => $event::class,
            $this->dispatched,
        );
    }
}

/**
 * One queued job with the id 1, in an in-memory SQLite database.
 *
 * @return array{SaveIfJobRepository, RecordingSqliteConnection, SaveIfEvents}
 */
function saveIfFixture(
    ?RecordingSqliteConnection $connection = null,
): array {
    $connection ??= new RecordingSqliteConnection();
    $connection->createTable(
        'CREATE TABLE save_if_jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, status TEXT NOT NULL, '
        . 'claimed_by TEXT NULL, note TEXT NULL, secret TEXT NULL)',
    );
    $connection->execute('INSERT INTO save_if_jobs (id, status) VALUES (1, ?)', ['queued']);

    $container = new Container();
    $container->instance(EncryptorInterface::class, new FakeEncryptor());
    $metadataFactory = new EntityMetadataFactory($container);
    $hydrator = new EntityHydrator($metadataFactory, new CastResolver($container));
    $events = new SaveIfEvents();

    return [
        new SaveIfJobRepository($connection, $metadataFactory, $hydrator, eventDispatcher: $events),
        $connection,
        $events,
    ];
}

/**
 * One queued task with the id 1 and the timestamps of 2026-01-01, in an in-memory SQLite database.
 *
 * @return array{SaveIfTaskRepository, RecordingSqliteConnection}
 */
function saveIfTaskFixture(
    ?RecordingSqliteConnection $connection = null,
): array {
    $connection ??= new RecordingSqliteConnection();
    $connection->createTable(
        'CREATE TABLE save_if_tasks (id INTEGER PRIMARY KEY AUTOINCREMENT, status TEXT NOT NULL, '
        . 'claimed_by TEXT NULL, started_at TEXT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, memo TEXT NULL)',
    );
    $connection->execute(
        'INSERT INTO save_if_tasks (id, status, created_at, updated_at) VALUES (1, ?, ?, ?)',
        ['queued', '2026-01-01 00:00:00', '2026-01-01 00:00:00'],
    );

    $container = new Container();
    $metadataFactory = new EntityMetadataFactory($container);
    $hydrator = new EntityHydrator($metadataFactory, new CastResolver($container));

    return [new SaveIfTaskRepository($connection, $metadataFactory, $hydrator), $connection];
}

/**
 * One counter with the id 1 (3 attempts, paused), in an in-memory SQLite database.
 */
function saveIfCounterFixture(
    int $paused = 1,
): SaveIfCounterRepository {
    $connection = new RecordingSqliteConnection();
    $connection->createTable(
        'CREATE TABLE save_if_counters (id INTEGER PRIMARY KEY AUTOINCREMENT, attempts INTEGER NOT NULL, '
        . 'paused INTEGER NOT NULL, label TEXT NOT NULL)',
    );
    $connection->execute(
        'INSERT INTO save_if_counters (id, attempts, paused, label) VALUES (1, 3, ?, ?)',
        [$paused, 'a'],
    );

    $container = new Container();
    $metadataFactory = new EntityMetadataFactory($container);

    return new SaveIfCounterRepository(
        $connection,
        $metadataFactory,
        new EntityHydrator($metadataFactory, new CastResolver($container)),
    );
}

/**
 * The number of UPDATE statements a connection has executed.
 */
function saveIfUpdateCount(
    RecordingSqliteConnection $connection,
): int {
    return count(array_filter(
        $connection->executed,
        fn (array $entry): bool => str_starts_with($entry['sql'], 'UPDATE'),
    ));
}

describe('Repository::saveIf()', function (): void {
    it('saves the changes and returns true when the row matches the expected values', function (): void {
        [$repository, $connection, $events] = saveIfFixture();
        $job = $repository->findOrFail(1);
        $job->status = SaveIfStatus::Running;

        $saved = $repository->saveIf($job, ['status' => 'queued']);
        $repository->save($job);

        expect($saved)->toBeTrue()
            ->and($connection->query('SELECT status FROM save_if_jobs WHERE id = 1'))->toBe([['status' => 'running']])
            ->and($events->names())->toBe(
                [EntityUpdating::class, EntityUpdated::class, EntityUpdating::class, EntityUpdated::class],
            )
            ->and(saveIfUpdateCount($connection))->toBe(1);
    });

    it('returns false, writes nothing and dispatches no EntityUpdated when the row does not match', function (): void {
        [$repository, $connection, $events] = saveIfFixture();
        $job = $repository->findOrFail(1);
        $connection->execute('UPDATE save_if_jobs SET status = ? WHERE id = 1', ['running']);
        $job->claimedBy = 'worker-1';

        $matched = $repository->saveIf($job, ['status' => 'queued']);
        $row = $connection->query('SELECT status, claimed_by FROM save_if_jobs WHERE id = 1');
        $connection->execute('DELETE FROM save_if_jobs WHERE id = 1');
        $job->claimedBy = 'worker-2';
        $matchedGone = $repository->saveIf($job, ['status' => 'queued']);

        expect($matched)->toBeFalse()
            ->and($matchedGone)->toBeFalse()
            ->and($row)->toBe([['status' => 'running', 'claimed_by' => null]])
            ->and($events->names())->toBe([EntityUpdating::class, EntityUpdating::class]);
    });

    it('converts the new and the expected values with the property casts and sets updated-at', function (): void {
        [$repository, $connection] = saveIfTaskFixture();
        $task = $repository->findOrFail(1);
        $task->status = SaveIfStatus::Running;
        $task->startedAt = new DateTimeImmutable('2026-03-01 12:00:00', new DateTimeZone('UTC'));

        $saved = $repository->saveIf($task, [
            'status' => SaveIfStatus::Queued,
            'created_at' => new DateTimeImmutable('2026-01-01 00:00:00', new DateTimeZone('UTC')),
        ]);

        expect($saved)->toBeTrue()
            ->and($connection->query('SELECT status, started_at, updated_at FROM save_if_tasks WHERE id = 1'))
            ->toBe(
                [['status' => 'running', 'started_at' => '2026-03-01 12:00:00', 'updated_at' => '2026-10-05 12:00:00']],
            )
            ->and($task->updatedAt->format('Y-m-d H:i:s'))->toBe('2026-10-05 12:00:00');
    });

    it('matches a null expectation with IS NULL', function (): void {
        [$repository, $connection] = saveIfFixture();
        $job = $repository->findOrFail(1);
        $job->status = SaveIfStatus::Running;

        $unclaimed = $repository->saveIf($job, ['claimedBy' => null]);
        $connection->execute('UPDATE save_if_jobs SET claimed_by = ? WHERE id = 1', ['worker-2']);
        $job->status = SaveIfStatus::Done;
        $claimed = $repository->saveIf($job, ['claimedBy' => null]);

        expect($unclaimed)->toBeTrue()
            ->and($claimed)->toBeFalse()
            ->and($connection->query('SELECT status FROM save_if_jobs WHERE id = 1'))->toBe([['status' => 'running']]);
    });

    it('throws when an unchanged guarded property contradicts the expected value', function (): void {
        [$repository, $connection, $events] = saveIfFixture();
        $connection->execute('UPDATE save_if_jobs SET status = ? WHERE id = 1', ['running']);
        $job = $repository->findOrFail(1);
        $connection->execute('UPDATE save_if_jobs SET status = ? WHERE id = 1', ['queued']);
        $job->status = SaveIfStatus::Running;
        $job->claimedBy = 'worker-1';

        $attempt = fn () => $repository->saveIf($job, ['status' => SaveIfStatus::Queued]);

        expect($attempt)->toThrow(RepositoryException::class, 'status')
            ->and($connection->query('SELECT status, claimed_by FROM save_if_jobs WHERE id = 1'))
            ->toBe([['status' => 'queued', 'claimed_by' => null]])
            ->and($events->names())->toBe([EntityUpdating::class]);

        $connection->execute(
            'UPDATE save_if_jobs SET status = ?, claimed_by = ? WHERE id = 1',
            ['queued', 'worker-0'],
        );
        $claimed = $repository->findOrFail(1);
        $connection->execute('UPDATE save_if_jobs SET claimed_by = NULL WHERE id = 1');
        $claimed->status = SaveIfStatus::Running;

        expect(fn () => $repository->saveIf($claimed, ['claimedBy' => null]))
            ->toThrow(RepositoryException::class, 'claimedBy');

        [$tasks] = saveIfTaskFixture();
        $task = $tasks->findOrFail(1);
        $task->claimedBy = 'worker-1';
        $otherInstant = new DateTimeImmutable('2026-02-02 00:00:00', new DateTimeZone('UTC'));

        expect($tasks->saveIf($task, ['updatedAt' => $otherInstant]))->toBeFalse()
            ->and($tasks->saveIf($task, ['id' => 2]))->toBeFalse();

        [$jobs, $jobConnection] = saveIfFixture();
        $unloaded = new SaveIfJob();
        $unloaded->id = 1;
        $unloaded->status = SaveIfStatus::Running;

        expect($jobs->saveIf($unloaded, ['claimedBy' => 'worker-9']))->toBeFalse()
            ->and($jobConnection->query('SELECT status FROM save_if_jobs WHERE id = 1'))->toBe(
                [['status' => 'queued']],
            );

        $loaded = $jobs->findOrFail(1);
        $loaded->status = SaveIfStatus::Running;
        unset($loaded->claimedBy);

        expect($jobs->saveIf($loaded, ['claimedBy' => 'worker-9']))->toBeFalse();
    });

    it('writes what an EntityUpdating observer changed', function (): void {
        [$repository, $connection, $events] = saveIfFixture();
        $events->observer = function (Event $event): void {
            if ($event instanceof EntityUpdating) {
                $event->entity->claimedBy = 'observer';
            }
        };
        $job = $repository->findOrFail(1);
        $job->status = SaveIfStatus::Running;

        $saved = $repository->saveIf($job, ['status' => 'queued']);

        expect($saved)->toBeTrue()
            ->and($connection->query('SELECT status, claimed_by FROM save_if_jobs WHERE id = 1'))
            ->toBe([['status' => 'running', 'claimed_by' => 'observer']]);

        $events->observer = function (Event $event): void {
            if ($event instanceof EntityUpdating) {
                $event->entity->id = 2;
            }
        };
        $job->status = SaveIfStatus::Done;

        expect(fn () => $repository->saveIf($job, ['status' => 'running']))->toThrow(RepositoryException::class, 'id');
    });

    it(
        'throws before any event for empty expectations, an unknown key, a value cast to null, an entity that was never saved and an encrypted property',
        function (): void {
            [$repository, , $events] = saveIfFixture();
            $job = $repository->findOrFail(1);
            $job->status = SaveIfStatus::Running;
            $moved = $repository->findOrFail(1);
            $moved->id = 5;
            $keyless = $repository->findOrFail(1);
            $keyless->id = null;
            $task = new SaveIfTask();
            $task->id = 1;

            expect(fn () => $repository->saveIf($job, []))->toThrow(RepositoryException::class)
                ->and(fn () => $repository->saveIf($job, ['statuss' => 'queued']))->toThrow(
                    RepositoryException::class,
                    'statuss',
                )
                ->and(fn () => $repository->saveIf($job, ['note' => '']))->toThrow(RepositoryException::class, 'note')
                ->and(fn () => $repository->saveIf(new SaveIfJob(), ['status' => 'queued']))->toThrow(
                    RepositoryException::class,
                    'never saved',
                )
                ->and(fn () => $repository->saveIf($job, ['secret' => 'x']))->toThrow(EntityException::class, 'secret')
                ->and(fn () => $repository->saveIf($task, ['status' => 'queued']))->toThrow(
                    RepositoryException::class,
                    'expects entity of type',
                )
                ->and(fn () => $repository->saveIf($moved, ['status' => 'queued']))->toThrow(
                    RepositoryException::class,
                    'id',
                )
                ->and(fn () => $repository->saveIf($keyless, ['status' => 'queued']))->toThrow(
                    RepositoryException::class,
                    'loaded or saved before',
                )
                ->and($events->dispatched)->toBeEmpty();
        },
    );

    it('answers whether the row matches when nothing changed, without an UPDATE', function (): void {
        [$repository, $connection, $events] = saveIfFixture();
        $job = $repository->findOrFail(1);

        $matches = $repository->saveIf($job, ['status' => 'queued']);
        $eventsAfterMatch = $events->names();
        $connection->execute('UPDATE save_if_jobs SET status = ? WHERE id = 1', ['running']);
        $updatesBefore = saveIfUpdateCount($connection);
        $moved = $repository->saveIf($job, ['status' => 'queued']);
        $connection->execute('DELETE FROM save_if_jobs WHERE id = 1');
        $gone = $repository->saveIf($job, ['status' => 'queued']);

        [$tasks, $taskConnection] = saveIfTaskFixture();
        $task = $tasks->findOrFail(1);
        $updatedAt = $task->updatedAt;
        $taskMatches = $tasks->saveIf($task, ['status' => 'queued']);

        expect($matches)->toBeTrue()
            ->and($eventsAfterMatch)->toBe([EntityUpdating::class, EntityUpdated::class])
            ->and($moved)->toBeFalse()
            ->and($gone)->toBeFalse()
            ->and($events->names())->toBe([
                EntityUpdating::class,
                EntityUpdated::class,
                EntityUpdating::class,
                EntityUpdating::class,
            ])
            ->and(saveIfUpdateCount($connection))->toBe($updatesBefore)
            ->and($taskMatches)->toBeTrue()
            ->and($task->updatedAt)->toBe($updatedAt)
            ->and(saveIfUpdateCount($taskConnection))->toBe(0);

        $reads = [];

        foreach (['pgsql', 'mysql', 'sqlite'] as $driver) {
            $server = new SaveIfServerConnection($driver);
            [$serverRepository] = saveIfFixture($server);
            $serverJob = $serverRepository->findOrFail(1);
            $server->queries = [];

            $answer = $serverRepository->saveIf($serverJob, ['status' => 'queued']);
            $reads[$driver] = [
                $answer,
                $server->queries[0]['onPrimary'],
                str_ends_with($server->queries[0]['sql'], ' FOR UPDATE'),
            ];
        }

        expect($reads)->toBe([
            'pgsql' => [true, true, true],
            'mysql' => [true, true, true],
            'sqlite' => [true, true, false],
        ]);
    });

    it('keeps the changes pending and updated-at as it was when the row does not match', function (): void {
        [$repository, $connection] = saveIfTaskFixture();
        $task = $repository->findOrFail(1);
        $updatedAt = $task->updatedAt;
        $connection->execute('UPDATE save_if_tasks SET status = ? WHERE id = 1', ['running']);
        $task->claimedBy = 'worker-1';

        $matched = $repository->saveIf($task, ['status' => 'queued']);
        $updatedAtAfter = $task->updatedAt;
        $connection->execute('UPDATE save_if_tasks SET status = ? WHERE id = 1', ['queued']);
        $repository->save($task);

        $unloaded = new SaveIfTask();
        $unloaded->id = 1;
        $unloaded->status = SaveIfStatus::Running;
        $unloadedMatched = $repository->saveIf($unloaded, ['status' => 'running']);

        expect($matched)->toBeFalse()
            ->and($updatedAtAfter)->toBe($updatedAt)
            ->and($connection->query('SELECT claimed_by FROM save_if_tasks WHERE id = 1'))->toBe(
                [['claimed_by' => 'worker-1']],
            )
            ->and($unloadedMatched)->toBeFalse()
            ->and(new ReflectionProperty($unloaded, 'updatedAt')->isInitialized($unloaded))->toBeFalse();
    });

    it('returns true on MySQL when the row already holds the new values', function (): void {
        $server = new SaveIfServerConnection('mysql');
        [$tasks] = saveIfTaskFixture($server);
        $task = $tasks->findOrFail(1);
        $task->status = SaveIfStatus::Running;
        $server->execute(
            'UPDATE save_if_tasks SET status = ?, updated_at = ? WHERE id = 1',
            ['running', '2026-10-05 12:00:00'],
        );
        $server->reportsNoRows = true;
        $server->queries = [];

        $saved = $tasks->saveIf($task, ['claimedBy' => null]);

        expect($saved)->toBeTrue()
            ->and($server->queries)->toHaveCount(1)
            ->and($server->queries[0]['sql'])->toBe(
                'SELECT 1 FROM "save_if_tasks" WHERE "id" = ? AND "claimed_by" IS NULL '
                . 'AND "status" <=> ? AND "updated_at" <=> ? FOR UPDATE',
            )
            ->and($server->queries[0]['bindings'])->toBe([1, 'running', '2026-10-05 12:00:00'])
            ->and($server->queries[0]['onPrimary'])->toBeTrue()
            ->and($task->updatedAt->format('Y-m-d H:i:s'))->toBe('2026-10-05 12:00:00');
    });

    it('runs no lookup on other drivers', function (): void {
        $answers = [];

        foreach (['pgsql', 'sqlite'] as $driver) {
            $server = new SaveIfServerConnection($driver);
            [$tasks] = saveIfTaskFixture($server);
            $task = $tasks->findOrFail(1);
            $task->status = SaveIfStatus::Running;
            $server->execute(
                'UPDATE save_if_tasks SET status = ?, updated_at = ? WHERE id = 1',
                ['running', '2026-10-05 12:00:00'],
            );
            $server->reportsNoRows = true;
            $server->queries = [];

            $answers[$driver] = [$tasks->saveIf($task, ['claimedBy' => null]), $server->queries];
        }

        expect($answers)->toBe(['pgsql' => [false, []], 'sqlite' => [false, []]]);
    });

    it('writes companion changes in the same guarded update', function (): void {
        [$tasks, $connection] = saveIfTaskFixture();
        $task = $tasks->findOrFail(1);
        $memo = new SaveIfTaskMemo();
        $memo->memo = 'first';
        $task->attachCompanion($memo);
        $task->status = SaveIfStatus::Running;

        $saved = $tasks->saveIf($task, ['claimedBy' => null]);
        $updatesAfterSave = saveIfUpdateCount($connection);
        $tasks->save($task);
        $updatesAfterSecondSave = saveIfUpdateCount($connection);

        $other = $tasks->findOrFail(1);
        $otherMemo = new SaveIfTaskMemo();
        $otherMemo->memo = 'second';
        $other->attachCompanion($otherMemo);
        $other->status = SaveIfStatus::Done;
        $connection->execute('UPDATE save_if_tasks SET claimed_by = ? WHERE id = 1', ['worker-8']);

        $refused = $tasks->saveIf($other, ['claimedBy' => null]);
        $memoAfterRefusal = $connection->query('SELECT memo FROM save_if_tasks WHERE id = 1');
        $tasks->save($other);

        expect($saved)->toBeTrue()
            ->and($updatesAfterSave)->toBe(1)
            ->and($updatesAfterSecondSave)->toBe(1)
            ->and($refused)->toBeFalse()
            ->and($memoAfterRefusal)->toBe([['memo' => 'first']])
            ->and($connection->query('SELECT status, memo FROM save_if_tasks WHERE id = 1'))
            ->toBe([['status' => 'done', 'memo' => 'second']]);
    });

    it('refuses a companion\'s column as an expected key', function (): void {
        [$tasks, $connection] = saveIfTaskFixture();
        $task = $tasks->findOrFail(1);
        $memo = new SaveIfTaskMemo();
        $memo->memo = 'first';
        $task->attachCompanion($memo);
        $task->status = SaveIfStatus::Running;

        $attempt = fn () => $tasks->saveIf($task, ['memo' => 'first']);

        expect($attempt)->toThrow(RepositoryException::class, 'memo')
            ->and(saveIfUpdateCount($connection))->toBe(0);
    });

    it('compares an expected bool by the property\'s type in the stale check', function (): void {
        $pausedCounters = saveIfCounterFixture();
        $paused = $pausedCounters->findOrFail(1);
        $paused->label = 'b';
        $runningCounters = saveIfCounterFixture(paused: 0);
        $running = $runningCounters->findOrFail(1);
        $running->label = 'c';

        expect($pausedCounters->saveIf($paused, ['paused' => 1]))->toBeTrue()
            ->and($runningCounters->saveIf($running, ['paused' => 0]))->toBeTrue()
            ->and($runningCounters->findOrFail(1)->label)->toBe('c');
    });

    it('compares an expected value by the property\'s type in the stale check', function (): void {
        $counters = saveIfCounterFixture();
        $counter = $counters->findOrFail(1);
        $counter->label = 'b';

        $saved = $counters->saveIf($counter, ['attempts' => '3', 'paused' => 1]);

        expect($saved)->toBeTrue()
            ->and($counters->findOrFail(1)->label)->toBe('b');
    });
});
