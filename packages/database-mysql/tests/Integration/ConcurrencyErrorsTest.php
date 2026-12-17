<?php

declare(strict_types=1);

namespace Marko\Database\MySql\Tests\Integration;

use Marko\Database\Exceptions\DeadlockException;
use Marko\Database\Exceptions\LockTimeoutException;
use Marko\Database\Exceptions\SerializationFailureException;
use Marko\Database\MySql\Connection\MySqlConnection;
use Marko\Database\MySql\Query\MySqlQueryBuilder;
use Marko\Database\MySql\Tests\Fixtures\Concurrency\Contender;
use Marko\Database\MySql\Tests\Fixtures\IntegrationDatabase;

/*
 * Deadlocks and lock timeouts against a real MySQL server. Uses the
 * MARKO_TEST_MYSQL_* variables and skips when they are unset. Creates and
 * drops the concurrency_items table.
 *
 * Settings come from tests/Fixtures/IntegrationDatabase. With
 * MARKO_INTEGRATION_REQUIRED set (CI), a missing host fails instead of
 * skipping. Part of the integration-services group.
 */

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
    $this->connection->execute('DROP TABLE IF EXISTS concurrency_items');
    $this->connection->execute('CREATE TABLE concurrency_items (id INT PRIMARY KEY, n INT NOT NULL) ENGINE=InnoDB');

    // Rows 3..40 let a contender modify far more rows than this session, so
    // InnoDB picks this session (the smaller transaction) as the deadlock victim.
    $rows = implode(', ', array_map(fn (int $id): string => "($id, 0)", range(1, 40)));
    $this->connection->execute("INSERT INTO concurrency_items (id, n) VALUES $rows");
});

afterEach(function (): void {
    if (isset($this->connection)) {
        $this->observer->reset();
        $this->observer->disconnect();
        $this->connection->reset();
        $this->connection->execute('DROP TABLE IF EXISTS concurrency_items');
        $this->connection->disconnect();
    }
});

describe('MySQL concurrency errors', function (): void {
    it('raises DeadlockException in one of two deadlocked sessions', function (): void {
        $this->connection->beginTransaction();
        $this->connection->execute('UPDATE concurrency_items SET n = n + 1 WHERE id = 1');
        $contender = Contender::start(
            $this->observer,
            'UPDATE concurrency_items SET n = n + 1 WHERE id = 2',
            'UPDATE concurrency_items SET n = n + 1 WHERE id = 1',
        );

        try {
            $this->connection->execute('UPDATE concurrency_items SET n = n + 1 WHERE id = 2');
            $this->connection->commit();
            $mine = 'committed';
        } catch (DeadlockException) {
            $this->connection->rollback();
            $mine = DeadlockException::class;
        }

        expect([$mine, Contender::finish($contender)])->toEqualCanonicalizing([
            DeadlockException::class,
            'committed',
        ])->and($this->connection->transactionLevel())->toBe(0);
    });

    it('raises LockTimeoutException when noWait meets a locked row', function (): void {
        $this->connection->beginTransaction();
        $this->connection->execute('UPDATE concurrency_items SET n = 1 WHERE id = 1');

        $this->observer->beginTransaction();
        $contend = fn () => new MySqlQueryBuilder($this->observer)
            ->table('concurrency_items')
            ->where('id', '=', 1)
            ->lockForUpdate()
            ->noWait()
            ->get();

        // MySQL reports NOWAIT with 3572; MariaDB has no such error and reports 1205
        expect($contend)->toThrow(
            LockTimeoutException::class,
            IntegrationDatabase::isMariaDb($this->connection) ? 'Lock wait timeout exceeded' : 'NOWAIT is set',
        );

        $this->observer->rollback();
        $this->connection->rollback();
    });

    it('raises LockTimeoutException when the lock wait timeout expires', function (): void {
        $this->connection->beginTransaction();
        $this->connection->execute('UPDATE concurrency_items SET n = 1 WHERE id = 1');

        $this->observer->execute('SET SESSION innodb_lock_wait_timeout = 1');
        $this->observer->beginTransaction();

        expect(fn () => $this->observer->execute('UPDATE concurrency_items SET n = 2 WHERE id = 1'))
            ->toThrow(LockTimeoutException::class, 'Lock wait timeout exceeded');

        $this->observer->rollback();
        $this->connection->rollback();
    });

    it('surfaces the deadlock from a nested transaction and retries at the outermost level', function (): void {
        $attempts = 0;
        $contenderOutcome = null;

        $this->connection->transaction(function () use (&$attempts, &$contenderOutcome): void {
            $attempts++;
            $attempt = $attempts;

            $this->connection->transaction(function () use ($attempt, &$contenderOutcome): void {
                $this->connection->execute('UPDATE concurrency_items SET n = n + 1 WHERE id = 1');

                if ($attempt === 1) {
                    // The contender updates rows 2..40, so this session is the
                    // smaller transaction and InnoDB rolls it back.
                    $contender = Contender::start(
                        $this->observer,
                        'UPDATE concurrency_items SET n = n + 1 WHERE id >= 2',
                        'UPDATE concurrency_items SET n = n + 1 WHERE id = 1',
                    );

                    try {
                        $this->connection->execute('UPDATE concurrency_items SET n = n + 1 WHERE id = 2');
                    } finally {
                        $contenderOutcome = Contender::finish($contender);
                    }
                }
            });
        }, attempts: 2);

        $rows = $this->observer->query('SELECT id, n FROM concurrency_items WHERE id IN (1, 2) ORDER BY id');

        expect($attempts)->toBe(2)
            ->and($contenderOutcome)->toBe('committed')
            ->and(array_column($rows, 'n'))->toBe([2, 1])
            ->and($this->connection->transactionLevel())->toBe(0);
    });
});

/*
 * MariaDB 11.8+ defaults to innodb_snapshot_isolation=ON: a REPEATABLE READ
 * transaction that writes a row another transaction changed after its
 * snapshot fails with 1020 (ER_CHECKREAD). MySQL lets the write through
 * (a lost update), so these run only on MariaDB. The CI MariaDB run sets
 * MARKO_TEST_MYSQL_SERVER=mariadb, so they cannot skip there.
 */
describe('MariaDB snapshot conflicts', function (): void {
    beforeEach(function (): void {
        if (!IntegrationDatabase::isMariaDb($this->connection)) {
            $this->markTestSkipped('MySQL never raises 1020 for a snapshot conflict; this needs MariaDB 11.8+.');
        }

        // The 11.8 defaults, set explicitly so a server configured otherwise still conflicts
        $this->connection->execute('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->connection->execute('SET SESSION innodb_snapshot_isolation = ON');
    });

    it('raises SerializationFailureException when MariaDB detects a snapshot conflict', function (): void {
        $this->connection->beginTransaction();
        $this->connection->query('SELECT n FROM concurrency_items WHERE id = 1');
        $this->observer->execute('UPDATE concurrency_items SET n = 10 WHERE id = 1');

        $write = fn () => $this->connection->execute('UPDATE concurrency_items SET n = 1 WHERE id = 1');

        expect($write)->toThrow(SerializationFailureException::class, 'Record has changed since last read');

        $this->connection->rollback();
    });

    it('retries a MariaDB snapshot conflict to success with transaction attempts', function (): void {
        $attempts = 0;

        // Read-modify-write: the first attempt reads n, a concurrent session
        // changes it, and the write fails instead of losing that update
        $this->connection->transaction(function () use (&$attempts): void {
            $attempts++;
            $n = (int) $this->connection->query('SELECT n FROM concurrency_items WHERE id = 1')[0]['n'];

            if ($attempts === 1) {
                $this->observer->execute('UPDATE concurrency_items SET n = n + 10 WHERE id = 1');
            }

            $this->connection->execute('UPDATE concurrency_items SET n = ? WHERE id = 1', [$n + 1]);
        }, attempts: 2);

        $n = (int) $this->observer->query('SELECT n FROM concurrency_items WHERE id = 1')[0]['n'];

        expect($attempts)->toBe(2)
            ->and($n)->toBe(11)
            ->and($this->connection->transactionLevel())->toBe(0);
    });
});
