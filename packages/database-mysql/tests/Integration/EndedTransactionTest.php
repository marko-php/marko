<?php

declare(strict_types=1);

namespace Marko\Database\MySql\Tests\Integration;

use Marko\Database\Exceptions\DeadlockException;
use Marko\Database\Exceptions\QueryException;
use Marko\Database\Exceptions\TransactionException;
use Marko\Database\MySql\Connection\MySqlConnection;
use Marko\Database\MySql\Tests\Fixtures\Concurrency\Contender;
use Marko\Database\MySql\Tests\Fixtures\IntegrationDatabase;
use RuntimeException;

/*
 * A transaction the server ended on its own (a deadlock, DDL) against a real MySQL or MariaDB server.
 * Uses the MARKO_TEST_MYSQL_* variables and skips when they are unset. Creates and drops the
 * ended_transaction_items table. Part of the integration-services group.
 */

/**
 * Open a transaction on $connection unless one is open, update row 1, and deadlock it against a contender
 * that holds rows 2..40, so this session is always the victim. Catches the DeadlockException and returns it
 * with the transaction still open on the PHP side.
 */
function endTransactionWithDeadlock(
    MySqlConnection $connection,
    MySqlConnection $observer,
): DeadlockException {
    if (!$connection->inTransaction()) {
        $connection->beginTransaction();
    }

    $connection->execute('UPDATE ended_transaction_items SET n = n + 1 WHERE id = 1');
    $contender = Contender::start(
        $observer,
        'UPDATE ended_transaction_items SET n = n + 1 WHERE id >= 2',
        'UPDATE ended_transaction_items SET n = n + 1 WHERE id = 1',
    );

    try {
        $connection->execute('UPDATE ended_transaction_items SET n = n + 1 WHERE id = 2');
    } catch (DeadlockException $deadlock) {
        return $deadlock;
    } finally {
        Contender::finish($contender);
    }

    throw new RuntimeException('The contender did not deadlock this session');
}

pest()->group('integration-services');

beforeEach(function (): void {
    $config = IntegrationDatabase::config();

    if ($config === null) {
        $this->markTestSkipped(
            IntegrationDatabase::SKIP_REASON,
        );
    }

    $this->connection = new MySqlConnection($config);
    $this->observer = new MySqlConnection($config);
    $this->connection->execute('DROP TABLE IF EXISTS ended_transaction_items');
    $this->connection->execute('DROP TABLE IF EXISTS ended_transaction_ddl');
    $this->connection->execute(
        'CREATE TABLE ended_transaction_items (id INT PRIMARY KEY, n INT NOT NULL) ENGINE=InnoDB',
    );

    $rows = implode(', ', array_map(fn (int $id): string => "($id, 0)", range(1, 40)));
    $this->connection->execute("INSERT INTO ended_transaction_items (id, n) VALUES $rows");
});

afterEach(function (): void {
    if (isset($this->connection)) {
        $this->observer->reset();
        $this->observer->disconnect();
        $this->connection->reset();
        $this->connection->execute('DROP TABLE IF EXISTS ended_transaction_items');
        $this->connection->execute('DROP TABLE IF EXISTS ended_transaction_ddl');
        $this->connection->disconnect();
    }
});

describe('MySQL transaction ended by the database', function (): void {
    it('throws at the next statement after a caught deadlock and stores nothing', function (): void {
        $deadlock = endTransactionWithDeadlock($this->connection, $this->observer);

        $thrown = null;

        try {
            $this->connection->execute('INSERT INTO ended_transaction_items (id, n) VALUES (100, 1)');
        } catch (TransactionException $e) {
            $thrown = $e;
        }

        $stored = $this->observer->query('SELECT id FROM ended_transaction_items WHERE id = 100');

        expect($thrown)->toBeInstanceOf(TransactionException::class)
            ->and($thrown->getPrevious())->toBe($deadlock)
            ->and($stored)->toBeEmpty()
            ->and($this->connection->transactionLevel())->toBe(1);

        $this->connection->rollback();

        expect($this->connection->query('SELECT 1 AS one'))->toBe([['one' => 1]])
            ->and($this->connection->transactionLevel())->toBe(0);
    });

    it('throws when a statement prepared earlier runs in an ended transaction', function (): void {
        $this->connection->beginTransaction();
        $insert = $this->connection->prepare('INSERT INTO ended_transaction_items (id, n) VALUES (?, 1)');
        $deadlock = endTransactionWithDeadlock($this->connection, $this->observer);

        $thrown = null;

        try {
            $insert->execute([100]);
        } catch (TransactionException $e) {
            $thrown = $e;
        }

        $stored = $this->observer->query('SELECT id FROM ended_transaction_items WHERE id = 100');

        expect($thrown)->toBeInstanceOf(TransactionException::class)
            ->and($thrown->getPrevious())->toBe($deadlock)
            ->and($stored)->toBeEmpty();

        $this->connection->rollback();
    });

    it('throws when a nested transaction starts in an ended transaction', function (): void {
        $deadlock = endTransactionWithDeadlock($this->connection, $this->observer);

        $thrown = null;

        try {
            $this->connection->beginTransaction();
        } catch (TransactionException $e) {
            $thrown = $e;
        }

        expect($thrown)->toBeInstanceOf(TransactionException::class)
            ->and($thrown->getPrevious())->toBe($deadlock)
            ->and($this->connection->transactionLevel())->toBe(1);

        $this->connection->rollback();

        expect($this->connection->transactionLevel())->toBe(0);
    });

    it('throws at commit after a caught deadlock and runs no after-commit callback', function (): void {
        $ran = [];
        $this->connection->beginTransaction();
        $this->connection->afterCommit(function () use (&$ran): void {
            $ran[] = 'commit';
        });
        $this->connection->afterRollback(function () use (&$ran): void {
            $ran[] = 'rollback';
        });
        $deadlock = endTransactionWithDeadlock($this->connection, $this->observer);

        $thrown = null;

        try {
            $this->connection->commit();
        } catch (TransactionException $e) {
            $thrown = $e;
        }

        expect($thrown)->toBeInstanceOf(TransactionException::class)
            ->and($thrown->getPrevious())->toBe($deadlock)
            ->and($ran)->toBe(['rollback'])
            ->and($this->connection->transactionLevel())->toBe(0);
    });

    it('closes a nested level as rolled back when the transaction has ended', function (): void {
        $ran = [];
        $this->connection->beginTransaction();
        $this->connection->beginTransaction();
        $this->connection->afterRollback(function () use (&$ran): void {
            $ran[] = 'nested rollback';
        });
        endTransactionWithDeadlock($this->connection, $this->observer);

        $thrown = null;

        try {
            $this->connection->commit();
        } catch (TransactionException $e) {
            $thrown = $e;
        }

        expect($thrown)->toBeInstanceOf(TransactionException::class)
            ->and($ran)->toBe(['nested rollback'])
            ->and($this->connection->transactionLevel())->toBe(1);

        $this->connection->rollback();

        expect($this->connection->transactionLevel())->toBe(0)
            ->and($this->connection->query('SELECT 1 AS one'))->toBe([['one' => 1]]);
    });

    it('rolls back a nested level without an error right after a deadlock', function (): void {
        $ran = [];
        $this->connection->beginTransaction();
        $this->connection->beginTransaction();
        $this->connection->afterRollback(function () use (&$ran): void {
            $ran[] = 'nested rollback';
        });
        endTransactionWithDeadlock($this->connection, $this->observer);

        $this->connection->rollback();

        expect($ran)->toBe(['nested rollback'])
            ->and($this->connection->transactionLevel())->toBe(1);

        $this->connection->rollback();

        expect($this->connection->transactionLevel())->toBe(0)
            ->and($this->connection->query('SELECT 1 AS one'))->toBe([['one' => 1]]);
    });

    it('throws at the statement after DDL ended the transaction', function (): void {
        $this->connection->beginTransaction();
        $this->connection->execute('INSERT INTO ended_transaction_items (id, n) VALUES (100, 1)');
        $this->connection->execute('CREATE TABLE ended_transaction_ddl (id INT PRIMARY KEY)');

        $thrown = null;

        try {
            $this->connection->execute('INSERT INTO ended_transaction_items (id, n) VALUES (101, 1)');
        } catch (TransactionException $e) {
            $thrown = $e;
        }

        $stored = $this->observer->query('SELECT id FROM ended_transaction_items WHERE id > 99 ORDER BY id');
        $tables = $this->observer->query("SHOW TABLES LIKE 'ended_transaction_ddl'");

        expect($thrown)->toBeInstanceOf(TransactionException::class)
            ->and($thrown->getPrevious())->toBeNull()
            ->and(array_column($stored, 'id'))->toBe([100])
            ->and($tables)->toHaveCount(1);

        $this->connection->rollback();

        // A failed CREATE TABLE commits implicitly as well, and PDO's status is then stale
        $this->connection->beginTransaction();
        $this->connection->execute('INSERT INTO ended_transaction_items (id, n) VALUES (102, 1)');

        $failure = null;

        try {
            $this->connection->execute('CREATE TABLE ended_transaction_ddl (id INT PRIMARY KEY)');
        } catch (QueryException $e) {
            $failure = $e;
        }

        $thrown = null;

        try {
            $this->connection->execute('INSERT INTO ended_transaction_items (id, n) VALUES (103, 1)');
        } catch (TransactionException $e) {
            $thrown = $e;
        }

        $stored = $this->observer->query('SELECT id FROM ended_transaction_items WHERE id > 101 ORDER BY id');

        expect($failure)->toBeInstanceOf(QueryException::class)
            ->and($thrown)->toBeInstanceOf(TransactionException::class)
            ->and($thrown->getPrevious())->toBe($failure)
            ->and(array_column($stored, 'id'))->toBe([102]);

        $this->connection->rollback();
    });

    it('keeps the transaction usable after an ordinary failed statement', function (): void {
        $this->connection->beginTransaction();

        $failure = null;

        try {
            $this->connection->execute('INSERT INTO ended_transaction_items (id, n) VALUES (1, 1)');
        } catch (QueryException $e) {
            $failure = $e;
        }

        $this->connection->execute('INSERT INTO ended_transaction_items (id, n) VALUES (100, 1)');
        $this->connection->commit();

        $stored = $this->observer->query('SELECT id FROM ended_transaction_items WHERE id = 100');

        expect($failure)->toBeInstanceOf(QueryException::class)
            ->and($failure)->not->toBeInstanceOf(TransactionException::class)
            ->and($stored)->toHaveCount(1)
            ->and($this->connection->transactionLevel())->toBe(0);
    });

    it('keeps a healthy transaction open after a statement is prepared but not executed', function (): void {
        $this->connection->beginTransaction();
        $insert = $this->connection->prepare('INSERT INTO ended_transaction_items (id, n) VALUES (?, 1)');
        $this->connection->query('SELECT COUNT(*) AS total FROM ended_transaction_items');
        $insert->execute([100]);
        $this->connection->commit();

        $stored = $this->observer->query('SELECT id FROM ended_transaction_items WHERE id = 100');

        expect($stored)->toHaveCount(1)
            ->and($this->connection->transactionLevel())->toBe(0);
    });
});
