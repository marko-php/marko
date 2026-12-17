<?php

declare(strict_types=1);

namespace Marko\Database\Sqlite\Tests\Connection;

use Marko\Database\Exceptions\QueryException;
use Marko\Database\Exceptions\TransactionException;
use Marko\Database\Exceptions\UniqueConstraintViolationException;
use Marko\Database\Sqlite\Tests\Fixtures\ScriptedSqliteConnection;

/**
 * A connection with a table `unique_names` holding the row 'taken'.
 */
function connectionWithTakenName(): ScriptedSqliteConnection
{
    $connection = new ScriptedSqliteConnection();
    $connection->execute('CREATE TABLE unique_names (name TEXT UNIQUE)');
    $connection->execute("INSERT INTO unique_names (name) VALUES ('taken')");

    return $connection;
}

/**
 * connectionWithTakenName() with a transaction SQLite ended on its own: INSERT OR ROLLBACK of 'taken'
 * failed and rolled the whole transaction back.
 */
function connectionWithEndedTransaction(): ScriptedSqliteConnection
{
    $connection = connectionWithTakenName();
    $connection->beginTransaction();
    $connection->execute("INSERT INTO unique_names (name) VALUES ('first')");

    try {
        $connection->execute("INSERT OR ROLLBACK INTO unique_names (name) VALUES ('taken')");
    } catch (QueryException) {
        // SQLite rolled the transaction back; the connection still counts the level as open.
    }

    return $connection;
}

describe('SqliteConnection after SQLite ended the transaction', function (): void {
    it('throws at the next statement after INSERT OR ROLLBACK and stores nothing', function (): void {
        $connection = connectionWithEndedTransaction();

        expect(fn () => $connection->execute("INSERT INTO unique_names (name) VALUES ('stray')"))
            ->toThrow(TransactionException::class);

        $connection->rollback();

        expect($connection->query('SELECT name FROM unique_names ORDER BY name'))
            ->toBe([['name' => 'taken']]);
    });

    it('throws when a statement prepared earlier runs in an ended transaction', function (): void {
        $connection = connectionWithTakenName();
        $connection->beginTransaction();
        $insert = $connection->prepare('INSERT INTO unique_names (name) VALUES (?)');
        $insert->execute(['first']);

        try {
            $connection->execute("INSERT OR ROLLBACK INTO unique_names (name) VALUES ('taken')");
        } catch (QueryException) {
            // SQLite rolled the transaction back.
        }

        expect(fn () => $insert->execute(['stray']))->toThrow(TransactionException::class);

        $connection->rollback();

        expect($connection->query('SELECT name FROM unique_names ORDER BY name'))
            ->toBe([['name' => 'taken']]);
    });

    it('throws when a statement is prepared in an ended transaction', function (): void {
        $connection = connectionWithEndedTransaction();

        expect(fn () => $connection->prepare("INSERT INTO unique_names (name) VALUES ('stray')"))
            ->toThrow(TransactionException::class);
    });

    it('throws when a nested transaction starts in an ended transaction', function (): void {
        $connection = connectionWithEndedTransaction();

        expect(fn () => $connection->beginTransaction())->toThrow(TransactionException::class)
            ->and($connection->transactionLevel())->toBe(1)
            ->and($connection->scripted->inTransaction())->toBeFalse();
    });

    it('throws at commit and runs the after-rollback callbacks, not the after-commit ones', function (): void {
        $connection = connectionWithEndedTransaction();
        $ran = [];
        $connection->afterCommit(function () use (&$ran): void {
            $ran[] = 'commit';
        });
        $connection->afterRollback(function () use (&$ran): void {
            $ran[] = 'rollback';
        });

        expect(fn () => $connection->commit())->toThrow(TransactionException::class)
            ->and($ran)->toBe(['rollback'])
            ->and($connection->inTransaction())->toBeFalse()
            ->and($connection->scripted->statements)->not->toContain('COMMIT');
    });

    it('lets the original error leave a nested transaction() that SQLite rolled back', function (): void {
        $connection = connectionWithTakenName();

        $thrown = null;

        try {
            $connection->transaction(
                fn () => $connection->transaction(
                    fn () => $connection->execute("INSERT OR ROLLBACK INTO unique_names (name) VALUES ('taken')"),
                ),
            );
        } catch (QueryException $e) {
            $thrown = $e;
        }

        expect($thrown)->toBeInstanceOf(UniqueConstraintViolationException::class)
            ->and($connection->inTransaction())->toBeFalse();
    });

    it('keeps the transaction usable after an ordinary failed statement', function (): void {
        $connection = connectionWithTakenName();
        $connection->beginTransaction();
        $connection->execute("INSERT INTO unique_names (name) VALUES ('first')");

        try {
            $connection->execute("INSERT INTO unique_names (name) VALUES ('taken')");
        } catch (UniqueConstraintViolationException) {
            // An ordinary failed statement: the transaction stays open.
        }

        $connection->execute("INSERT INTO unique_names (name) VALUES ('second')");
        $connection->commit();

        expect($connection->query('SELECT name FROM unique_names ORDER BY name'))
            ->toBe([['name' => 'first'], ['name' => 'second'], ['name' => 'taken']]);
    });

    it('works normally again after the ended transaction is rolled back', function (): void {
        $connection = connectionWithEndedTransaction();
        $connection->rollback();

        $connection->execute("INSERT INTO unique_names (name) VALUES ('outside')");
        $connection->transaction(
            fn () => $connection->execute("INSERT INTO unique_names (name) VALUES ('inside')"),
        );

        expect($connection->inTransaction())->toBeFalse()
            ->and($connection->query('SELECT name FROM unique_names ORDER BY name'))
            ->toBe([['name' => 'inside'], ['name' => 'outside'], ['name' => 'taken']]);
    });
});
