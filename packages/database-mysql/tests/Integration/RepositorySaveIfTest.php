<?php

declare(strict_types=1);

namespace Marko\Database\MySql\Tests\Integration;

use Marko\Core\Contracts\ResettableInterface;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Connection\TransactionInterface;
use Marko\Database\Exceptions\SerializationFailureException;
use Marko\Database\MySql\Connection\MySqlConnection;
use Marko\Database\MySql\Tests\Fixtures\IntegrationDatabase;
use Marko\Database\MySql\Tests\Fixtures\SaveIf\Task;
use Marko\Database\MySql\Tests\Fixtures\SaveIf\TaskRepository;
use Marko\Database\MySql\Tests\Fixtures\SharedConnection\SharedConnectionContainer;

/*
 * Repository::saveIf() against a real MySQL or MariaDB server (see SharedConnectionTransactionTest for the
 * variables). These servers report changed rows, not matched ones, so an UPDATE of a row that already holds the
 * new values reports 0. Creates and drops the save_if_tasks table. Part of the integration-services group.
 */

pest()->group('integration-services');

/**
 * Whether the server fails an UPDATE of a row changed after the snapshot of the transaction (MariaDB 11.8+).
 */
function saveIfSnapshotIsolation(
    ConnectionInterface $connection,
): bool {
    $rows = $connection->query("SHOW VARIABLES LIKE 'innodb_snapshot_isolation'");

    return strtoupper((string) ($rows[0]['Value'] ?? '')) === 'ON';
}

/**
 * A task loaded from the row, changed the way a worker claims it.
 */
function saveIfClaimed(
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

    $this->observer = new MySqlConnection($config);
    $this->observer->execute('DROP TABLE IF EXISTS save_if_tasks');
    $this->observer->execute(
        'CREATE TABLE save_if_tasks (id INT AUTO_INCREMENT PRIMARY KEY, status VARCHAR(20) NOT NULL, '
        . 'claimed_by VARCHAR(20) NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL)',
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

describe('MySQL saveIf()', function (): void {
    it('returns true on MySQL when the row already holds the new values', function (): void {
        /** @var Task $task */
        $task = $this->tasks->findOrFail(1);
        $task->status = 'running';
        $this->observer->execute(
            'UPDATE save_if_tasks SET status = ?, updated_at = ? WHERE id = 1',
            ['running', '2026-10-05 12:00:00'],
        );

        $saved = $this->tasks->saveIf($task, ['claimedBy' => null]);

        expect($saved)->toBeTrue()
            ->and($task->updatedAt->format('Y-m-d H:i:s'))->toBe('2026-10-05 12:00:00');
    });

    it('lets only one of two sessions claim a row', function (): void {
        $mine = saveIfClaimed($this->tasks);
        $theirs = saveIfClaimed($this->rivalTasks);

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

        $claim = function (): array {
            $loser = saveIfClaimed($this->rivalTasks);
            $won = $this->tasks->saveIf(saveIfClaimed($this->tasks), ['status' => 'queued']);

            return [$won, $this->rivalTasks->saveIf($loser, ['status' => 'queued'])];
        };

        if (saveIfSnapshotIsolation($this->rivalConnection)) {
            expect(fn () => $this->rivalTransaction->transaction($claim))->toThrow(
                SerializationFailureException::class,
            );

            return;
        }

        expect($this->rivalTransaction->transaction($claim))->toBe([true, false]);
    });

    it('returns false on MySQL when only the guard fails', function (): void {
        /** @var Task $task */
        $task = $this->tasks->findOrFail(1);
        $task->status = 'running';
        $this->observer->execute(
            'UPDATE save_if_tasks SET status = ?, claimed_by = ?, updated_at = ? WHERE id = 1',
            ['running', 'worker-9', '2026-10-05 12:00:00'],
        );

        $saved = $this->tasks->saveIf($task, ['claimedBy' => null]);

        expect($saved)->toBeFalse()
            ->and($task->updatedAt->format('Y-m-d H:i:s'))->toBe('2026-01-01 00:00:00');
    });
});
