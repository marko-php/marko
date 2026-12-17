<?php

declare(strict_types=1);

namespace Marko\Database\Sqlite\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use Marko\Core\Container\Container;
use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Table;
use Marko\Database\Attributes\Timestamps;
use Marko\Database\Entity\Cast\CastResolver;
use Marko\Database\Entity\Entity;
use Marko\Database\Entity\EntityHydrator;
use Marko\Database\Entity\EntityMetadataFactory;
use Marko\Database\Repository\Repository;
use Marko\Database\Sqlite\Connection\SqliteConnection;
use Marko\Database\Sqlite\Tests\Fixtures\SqliteTestDatabase;
use RuntimeException;

/*
 * Repository::saveIf() on a real SQLite file: its rollback bookkeeping inside a transaction, and two
 * connections claiming one row. SQLite needs no service, so these always run.
 */

#[Table('save_if_guard_tasks')]
#[Timestamps]
class SaveIfGuardTask extends Entity
{
    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(length: 20)]
    public string $status = 'queued';

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(length: 20)]
    public ?string $claimedBy = null;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column]
    public DateTimeImmutable $createdAt;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column]
    public DateTimeImmutable $updatedAt;
}

/**
 * A clock fixed at 2026-10-05 12:00:00 UTC, so that two sessions bind the same updated-at.
 *
 * @extends Repository<SaveIfGuardTask>
 */
class SaveIfGuardTaskRepository extends Repository
{
    protected const string ENTITY_CLASS = SaveIfGuardTask::class;

    protected function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-10-05 12:00:00', new DateTimeZone('UTC'));
    }
}

/**
 * A repository on the connection, with its own metadata factory and hydrator.
 */
function saveIfGuardTasks(
    SqliteConnection $connection,
): SaveIfGuardTaskRepository {
    $container = new Container();
    $metadataFactory = new EntityMetadataFactory($container);

    return new SaveIfGuardTaskRepository(
        $connection,
        $metadataFactory,
        new EntityHydrator($metadataFactory, new CastResolver($container)),
    );
}

/**
 * Create the table with one queued task, the id 1.
 */
function saveIfGuardTable(
    SqliteConnection $connection,
): void {
    $connection->execute(
        'CREATE TABLE save_if_guard_tasks (id INTEGER PRIMARY KEY AUTOINCREMENT, status TEXT NOT NULL, '
        . 'claimed_by TEXT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)',
    );
    $connection->execute(
        'INSERT INTO save_if_guard_tasks (id, status, created_at, updated_at) VALUES (1, ?, ?, ?)',
        ['queued', '2026-01-01 00:00:00', '2026-01-01 00:00:00'],
    );
}

describe('SQLite saveIf()', function (): void {
    it('lets only one of two sessions claim a row', function (): void {
        SqliteTestDatabase::using(SqliteTestDatabase::FILE, function (SqliteTestDatabase $database): void {
            saveIfGuardTable($database->connection);
            $rival = $database->connect();
            $claims = [saveIfGuardTasks($database->connection), saveIfGuardTasks($rival)];
            $tasks = array_map(function (SaveIfGuardTaskRepository $repository): SaveIfGuardTask {
                $task = $repository->findOrFail(1);
                $task->status = 'running';
                $task->claimedBy = 'worker';

                return $task;
            }, $claims);

            $answers = array_map(
                fn (SaveIfGuardTaskRepository $repository, SaveIfGuardTask $task): bool => $repository->saveIf(
                    $task,
                    ['status' => 'queued'],
                ),
                $claims,
                $tasks,
            );
            $row = $database->connection->query('SELECT status, claimed_by FROM save_if_guard_tasks WHERE id = 1');
            $rival->disconnect();

            expect($answers)->toBe([true, false])
                ->and($row)->toBe([['status' => 'running', 'claimed_by' => 'worker']]);
        });
    });

    it('puts the entity back when the transaction rolls back', function (): void {
        SqliteTestDatabase::using(SqliteTestDatabase::FILE, function (SqliteTestDatabase $database): void {
            $connection = $database->connection;
            saveIfGuardTable($connection);
            $tasks = saveIfGuardTasks($connection);
            $task = $tasks->findOrFail(1);
            $task->status = 'running';

            try {
                $connection->transaction(function () use ($tasks, $task): never {
                    $saved = $tasks->saveIf($task, ['status' => 'queued']);

                    expect($saved)->toBeTrue()
                        ->and($task->updatedAt->format('Y-m-d H:i:s'))->toBe('2026-10-05 12:00:00');

                    throw new RuntimeException('roll back');
                });
            } catch (RuntimeException) {
                // The transaction is rolled back
            }

            $rowAfterRollback = $connection->query('SELECT status, updated_at FROM save_if_guard_tasks WHERE id = 1');
            $tasks->save($task);

            expect($rowAfterRollback)->toBe([['status' => 'queued', 'updated_at' => '2026-01-01 00:00:00']])
                ->and($connection->query('SELECT status FROM save_if_guard_tasks WHERE id = 1'))->toBe(
                    [['status' => 'running']],
                );

            $refused = $tasks->findOrFail(1);
            $refused->claimedBy = 'worker-1';
            $updatedAt = $refused->updatedAt;
            $answer = null;

            try {
                $connection->transaction(function () use ($tasks, $refused, &$answer): never {
                    $answer = $tasks->saveIf($refused, ['claimedBy' => 'worker-0']);

                    throw new RuntimeException('roll back');
                });
            } catch (RuntimeException) {
                // The transaction is rolled back
            }

            expect($answer)->toBeFalse()
                ->and($refused->claimedBy)->toBe('worker-1')
                ->and($refused->updatedAt)->toBe($updatedAt);
        });
    });
});
