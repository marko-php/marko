<?php

declare(strict_types=1);

namespace Marko\Database\PgSql\Tests\Integration;

use Marko\Core\Contracts\ResettableInterface;
use Marko\Database\Connection\TransactionInterface;
use Marko\Database\PgSql\Connection\PgSqlConnection;
use Marko\Database\PgSql\Tests\Fixtures\IntegrationDatabase;
use Marko\Database\PgSql\Tests\Fixtures\SaveIf\Task;
use Marko\Database\PgSql\Tests\Fixtures\SaveIf\TaskRepository;
use Marko\Database\PgSql\Tests\Fixtures\SharedConnection\SharedConnectionContainer;

/*
 * Repository::saveIf() against a real PostgreSQL server (see SharedConnectionTransactionTest for the variables):
 * two sessions claiming one row. Creates and drops the save_if_tasks table. Part of the integration-services group.
 */

pest()->group('integration-services');

/**
 * A task loaded from the row, changed the way a worker claims it.
 */
function pgsqlSaveIfClaimed(
    TaskRepository $tasks,
): Task {
    /** @var Task $task */
    $task = $tasks->findOrFail(1);
    $task->status = 'running';
    $task->claimedBy = 'worker';

    return $task;
}

beforeEach(function (): void {
    $config = IntegrationDatabase::config();

    if ($config === null) {
        $this->markTestSkipped(IntegrationDatabase::SKIP_REASON);
    }

    $this->observer = new PgSqlConnection($config);
    $this->observer->execute('DROP TABLE IF EXISTS save_if_tasks');
    $this->observer->execute(
        'CREATE TABLE save_if_tasks (id SERIAL PRIMARY KEY, status VARCHAR(20) NOT NULL, '
        . 'claimed_by VARCHAR(20) NULL, created_at TIMESTAMP NOT NULL, updated_at TIMESTAMP NOT NULL)',
    );
    $this->observer->execute(
        'INSERT INTO save_if_tasks (id, status, created_at, updated_at) VALUES (1, ?, ?, ?)',
        ['queued', '2026-01-01 00:00:00', '2026-01-01 00:00:00'],
    );

    $container = SharedConnectionContainer::build($config);
    $this->tasks = $container->get(TaskRepository::class);
    $this->connection = $this->tasks->exposedConnection();

    // A second session: its own container, so its own connection.
    $rivalContainer = SharedConnectionContainer::build($config);
    $this->rivalTasks = $rivalContainer->get(TaskRepository::class);
    $this->rivalConnection = $this->rivalTasks->exposedConnection();
    $this->rivalTransaction = $rivalContainer->get(TransactionInterface::class);
});

afterEach(function (): void {
    foreach ([$this->connection ?? null, $this->rivalConnection ?? null] as $connection) {
        if ($connection === null) {
            continue;
        }

        if ($connection instanceof ResettableInterface) {
            $connection->reset();
        }

        $connection->disconnect();
    }

    if (isset($this->observer)) {
        $this->observer->execute('DROP TABLE IF EXISTS save_if_tasks');
        $this->observer->disconnect();
    }
});

describe('PostgreSQL saveIf()', function (): void {
    it('lets only one of two sessions claim a row', function (): void {
        $mine = pgsqlSaveIfClaimed($this->tasks);
        $theirs = pgsqlSaveIfClaimed($this->rivalTasks);

        $first = $this->tasks->saveIf($mine, ['status' => 'queued']);
        $second = $this->rivalTasks->saveIf($theirs, ['status' => 'queued']);

        expect($first)->toBeTrue()
            ->and($second)->toBeFalse()
            ->and($this->observer->query('SELECT status, claimed_by FROM save_if_tasks WHERE id = 1'))->toBe(
                [['status' => 'running', 'claimed_by' => 'worker']],
            );

        // The loser read the row inside a transaction before the winner committed.
        $this->observer->execute(
            'UPDATE save_if_tasks SET status = ?, claimed_by = NULL, updated_at = ? WHERE id = 1',
            ['queued', '2026-01-01 00:00:00'],
        );

        $answers = $this->rivalTransaction->transaction(function (): array {
            $loser = pgsqlSaveIfClaimed($this->rivalTasks);
            $won = $this->tasks->saveIf(pgsqlSaveIfClaimed($this->tasks), ['status' => 'queued']);

            return [$won, $this->rivalTasks->saveIf($loser, ['status' => 'queued'])];
        });

        expect($answers)->toBe([true, false]);
    });
});
