<?php

declare(strict_types=1);

namespace Marko\Database\MySql\Tests\Connection;

use Marko\Database\Config\DatabaseConfig;
use Marko\Database\Exceptions\DeadlockException;
use Marko\Database\Exceptions\LostConnectionException;
use Marko\Database\Exceptions\QueryException;
use Marko\Database\Exceptions\TransactionException;
use Marko\Database\MySql\Tests\Fixtures\LostConnection\LossyMySqlConnection;
use Marko\Database\MySql\Tests\Fixtures\LostConnection\LossyPdo;
use RuntimeException;

function makeEndedTransactionConnection(): LossyMySqlConnection
{
    return new LossyMySqlConnection(
        DatabaseConfig::fromArray([
            'driver' => 'mysql',
            'host' => 'localhost',
            'port' => 3306,
            'database' => 'test',
            'username' => 'test',
            'password' => 'test',
        ]),
    );
}

/**
 * Open a transaction, let one statement fail with a deadlock and catch it, then end the transaction on
 * the server the way a real server does: PDO still reports the transaction as open.
 */
function deadlockOpenTransaction(
    LossyMySqlConnection $connection,
): DeadlockException {
    if (!$connection->inTransaction()) {
        $connection->beginTransaction();
    }

    $connection->pdos[0]->executeFailures = [LossyPdo::deadlock()];

    try {
        $connection->execute('INSERT INTO items (name) VALUES (?)', ['first']);
    } catch (DeadlockException $deadlock) {
        $connection->pdos[0]->endTransactionOnServerKeepingStatus();

        return $deadlock;
    }

    throw new RuntimeException('The scripted deadlock did not surface');
}

describe('MySqlConnection transaction ended by the database', function (): void {
    it('throws again at every statement until the caller rolls back', function (): void {
        $connection = makeEndedTransactionConnection();
        $deadlock = deadlockOpenTransaction($connection);

        $statements = [
            'query' => fn () => $connection->query('SELECT name FROM items'),
            'execute' => fn () => $connection->execute('INSERT INTO items (name) VALUES (?)', ['second']),
            'prepare' => fn () => $connection->prepare('INSERT INTO items (name) VALUES (?)'),
        ];

        foreach ($statements as $statement) {
            $thrown = null;

            try {
                $statement();
            } catch (TransactionException $e) {
                $thrown = $e;
            }

            expect($thrown)->toBeInstanceOf(TransactionException::class)
                ->and($thrown->getPrevious())->toBe($deadlock)
                ->and($connection->transactionLevel())->toBe(1);
        }

        $connection->rollback();

        expect($connection->query('SELECT name FROM items'))->toBeEmpty()
            ->and($connection->transactionLevel())->toBe(0);
    });

    it('checks the server status once after a failed statement and never in a healthy transaction', function (): void {
        $connection = makeEndedTransactionConnection();
        $connection->beginTransaction();
        $pdo = $connection->pdos[0];

        $connection->execute('INSERT INTO items (name) VALUES (?)', ['a']);
        $connection->query('SELECT name FROM items');

        expect($pdo->statusChecks)->toBe(0);

        $pdo->executeFailures = [LossyPdo::syntaxError()];

        try {
            $connection->execute('INSERT INTO items (name) VALUES (?)', ['failing']);
        } catch (QueryException) {
            // An ordinary error: the transaction stays open
        }

        $connection->execute('INSERT INTO items (name) VALUES (?)', ['b']);
        $connection->query('SELECT name FROM items');
        $connection->execute('INSERT INTO items (name) VALUES (?)', ['c']);

        expect($pdo->statusChecks)->toBe(1);

        deadlockOpenTransaction($connection);

        foreach ([1, 2] as $ignored) {
            try {
                $connection->query('SELECT name FROM items');
            } catch (TransactionException) {
                // Every statement throws again, but the status is read once
            }
        }

        expect($pdo->statusChecks)->toBe(2);

        $connection->rollback();
        $connection->beginTransaction();
        $connection->execute('INSERT INTO items (name) VALUES (?)', ['d']);
        $connection->commit();

        expect($pdo->statusChecks)->toBe(2);
    });

    it('checks the server status after a prepared statement fails', function (): void {
        $connection = makeEndedTransactionConnection();
        $connection->beginTransaction();
        $pdo = $connection->pdos[0];
        $insert = $connection->prepare('INSERT INTO items (name) VALUES (?)');
        $pdo->executeFailures = [LossyPdo::deadlock()];

        $deadlock = null;

        try {
            $insert->execute(['first']);
        } catch (DeadlockException $e) {
            $deadlock = $e;
        }

        $pdo->endTransactionOnServerKeepingStatus();

        $thrown = null;

        try {
            $connection->query('SELECT name FROM items');
        } catch (TransactionException $e) {
            $thrown = $e;
        }

        expect($deadlock)->toBeInstanceOf(DeadlockException::class)
            ->and($thrown)->toBeInstanceOf(TransactionException::class)
            ->and($thrown->getPrevious())->toBe($deadlock)
            ->and($pdo->statusChecks)->toBe(1);
    });

    it('does not check the server status after a statement from an earlier connection fails', function (): void {
        $connection = makeEndedTransactionConnection();
        $connection->beginTransaction();
        $insert = $connection->prepare('INSERT INTO items (name) VALUES (?)');
        $connection->pdos[0]->executeFailures = [LossyPdo::syntaxError()];
        $connection->disconnect();
        $connection->beginTransaction();

        try {
            $insert->execute(['stale']);
        } catch (QueryException) {
            // The old statement fails on the old connection
        }

        $connection->query('SELECT name FROM items');

        expect($connection->pdos)->toHaveCount(2)
            ->and($connection->pdos[1]->statusChecks)->toBe(0);
    });

    it('reports a lost connection when the status check finds the server gone', function (): void {
        $connection = makeEndedTransactionConnection();
        deadlockOpenTransaction($connection);
        $connection->pdos[0]->execFailures = ['DO 0' => LossyPdo::lostConnection()];

        $first = null;

        try {
            $connection->query('SELECT name FROM items');
        } catch (LostConnectionException $e) {
            $first = $e;
        }

        $second = null;

        try {
            $connection->query('SELECT name FROM items');
        } catch (LostConnectionException $e) {
            $second = $e;
        }

        expect($first)->toBeInstanceOf(LostConnectionException::class)
            ->and($second)->toBeInstanceOf(LostConnectionException::class)
            ->and($connection->pdos)->toHaveCount(1)
            ->and($connection->transactionLevel())->toBe(1);

        $connection->rollback();

        expect($connection->transactionLevel())->toBe(0);
    });

    it('does not retry a transaction the database ended', function (): void {
        $connection = makeEndedTransactionConnection();
        $calls = 0;

        $run = function () use ($connection, &$calls): void {
            $connection->transaction(function () use ($connection, &$calls): void {
                $calls++;
                deadlockOpenTransaction($connection);
                $connection->execute('INSERT INTO items (name) VALUES (?)', ['second']);
            }, attempts: 3, backoff: 0);
        };

        expect($run)->toThrow(TransactionException::class)
            ->and($calls)->toBe(1)
            ->and($connection->transactionLevel())->toBe(0);
    });
});
