<?php

declare(strict_types=1);

namespace Marko\Database\MySql\Tests\Integration;

use Marko\Database\Exceptions\QueryException;
use Marko\Database\MySql\Connection\MySqlConnection;
use Marko\Database\MySql\Tests\Fixtures\Concurrency\Contender;
use Marko\Database\MySql\Tests\Fixtures\IntegrationDatabase;
use RuntimeException;

/*
 * The helper that starts a second session and waits until it is blocked on a row lock, against a real MySQL
 * or MariaDB server. Uses the MARKO_TEST_MYSQL_* variables and skips when they are unset. Creates and drops
 * the contender_items table. Part of the integration-services group.
 */

/**
 * Wait until the contender's row locks are gone. A contender that is still alive gets its lock and commits;
 * an ended one is rolled back by the server.
 */
function waitForContenderRows(
    MySqlConnection $connection,
): bool {
    $deadline = microtime(true) + 10.0;

    while (microtime(true) < $deadline) {
        try {
            $connection->query('SELECT id FROM contender_items WHERE id = 2 FOR UPDATE NOWAIT');

            return true;
        } catch (QueryException) {
            usleep(100_000);
        }
    }

    return false;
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
    $this->connection->execute('DROP TABLE IF EXISTS contender_items');
    $this->connection->execute('CREATE TABLE contender_items (id INT PRIMARY KEY, n INT NOT NULL) ENGINE=InnoDB');
    $this->connection->execute('INSERT INTO contender_items (id, n) VALUES (1, 0), (2, 0), (3, 0)');
});

afterEach(function (): void {
    if (isset($this->connection)) {
        $this->connection->reset();
        $this->observer->reset();
        $this->observer->disconnect();
        $this->connection->execute('DROP TABLE IF EXISTS contender_items');
        $this->connection->disconnect();
    }
});

describe('MySQL Contender', function (): void {
    it('ends the contender when the observer query fails', function (): void {
        $this->connection->beginTransaction();
        $this->connection->execute('UPDATE contender_items SET n = n + 1 WHERE id = 1');

        $observer = new class (IntegrationDatabase::config()) extends MySqlConnection
        {
            public function query(
                string $sql,
                array $bindings = [],
            ): array {
                throw new RuntimeException('The observer broke');
            }
        };

        $failure = null;

        try {
            Contender::start(
                $observer,
                'UPDATE contender_items SET n = n + 1 WHERE id = 2',
                'UPDATE contender_items JOIN (SELECT SLEEP(0.4) AS pause LIMIT 1) AS d SET n = n + 1 WHERE id = 1',
            );
        } catch (RuntimeException $e) {
            $failure = $e;
        }

        $this->connection->rollback();

        $released = waitForContenderRows($this->connection);

        expect($failure?->getMessage())->toBe('The observer broke')
            ->and($released)->toBeTrue()
            ->and(array_column($this->connection->query('SELECT n FROM contender_items ORDER BY id'), 'n'))
            ->toBe([0, 0, 0]);
    });

    it('sees the contender block when the first reads come before the block', function (): void {
        $this->connection->beginTransaction();
        $this->connection->execute('UPDATE contender_items SET n = n + 1 WHERE id = 1');

        // The second statement sleeps 0.4 s before it asks for the lock on row 1
        $contender = Contender::start(
            $this->observer,
            'UPDATE contender_items SET n = n + 1 WHERE id = 2',
            'UPDATE contender_items JOIN (SELECT SLEEP(0.4) AS pause LIMIT 1) AS d SET n = n + 1 WHERE id = 1',
        );

        $this->connection->rollback();

        expect(Contender::finish($contender))->toBe('committed');
    });

    it('ends the contender when it does not block in time', function (): void {
        $this->connection->beginTransaction();
        $this->connection->execute('UPDATE contender_items SET n = n + 1 WHERE id = 1');

        $failure = null;

        try {
            // Gives up at the first read, 2 s before the second statement asks for the lock on row 1
            Contender::start(
                $this->observer,
                'UPDATE contender_items SET n = n + 1 WHERE id = 2',
                'UPDATE contender_items JOIN (SELECT SLEEP(2) AS pause LIMIT 1) AS d SET n = n + 1 WHERE id = 1',
                0.0,
            );
        } catch (RuntimeException $e) {
            $failure = $e;
        }

        $this->connection->rollback();

        $released = waitForContenderRows($this->observer);

        expect($failure)->toBeInstanceOf(RuntimeException::class)
            ->and($failure->getMessage())->toContain('Timed out waiting for the contender session to block')
            ->and($released)->toBeTrue()
            ->and(array_column($this->observer->query('SELECT n FROM contender_items ORDER BY id'), 'n'))
            ->toBe([0, 0, 0]);
    });

    it('does not take the lock wait of another session for the contender\'s', function (): void {
        $this->connection->beginTransaction();
        $this->connection->execute('UPDATE contender_items SET n = n + 1 WHERE id = 1');

        // The first contender holds row 2 and waits for row 1: a lock wait that is not the second one's
        $foreign = Contender::start(
            $this->observer,
            'UPDATE contender_items SET n = n + 1 WHERE id = 2',
            'UPDATE contender_items SET n = n + 1 WHERE id = 1',
        );

        $failure = null;

        try {
            // Gives up at the first read, 2 s before the second statement asks for the lock on row 1
            Contender::start(
                $this->observer,
                'UPDATE contender_items SET n = n + 1 WHERE id = 3',
                'UPDATE contender_items JOIN (SELECT SLEEP(2) AS pause LIMIT 1) AS d SET n = n + 1 WHERE id = 1',
                0.0,
            );
        } catch (RuntimeException $e) {
            $failure = $e;
        }

        $this->connection->rollback();

        expect($failure)->toBeInstanceOf(RuntimeException::class)
            ->and($failure->getMessage())->toContain('Timed out waiting for the contender session to block')
            ->and(Contender::finish($foreign))->toBe('committed');
    });
});
