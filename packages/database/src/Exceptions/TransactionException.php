<?php

declare(strict_types=1);

namespace Marko\Database\Exceptions;

use Marko\Core\Exceptions\MarkoException;
use Marko\Core\Exceptions\UnsupportedFeature;
use Throwable;

/**
 * Exception thrown for transaction-related errors.
 */
class TransactionException extends MarkoException
{
    public static function connectionDoesNotSupportTransactions(
        string $connectionClass,
    ): UnsupportedTransactionFeatureException {
        return new UnsupportedTransactionFeatureException(new UnsupportedFeature(
            feature: 'transactions',
            driver: $connectionClass,
            suggestion: 'Bind ConnectionInterface to a connection that implements TransactionInterface, or bind '
                . 'TransactionInterface explicitly',
            context: 'Resolving TransactionInterface returns the shared ConnectionInterface instance, which must '
                . 'also implement TransactionInterface',
            message: "Connection '$connectionClass' does not support transactions",
        ));
    }

    public static function cannotRunPendingAfterCommitCallbacks(
        string $connectionClass,
    ): UnsupportedTransactionFeatureException {
        return new UnsupportedTransactionFeatureException(new UnsupportedFeature(
            feature: 'pending after-commit callbacks',
            driver: $connectionClass,
            suggestion: 'Use a connection that implements Marko\Database\Connection\PendingAfterCommitInterface (the '
                . 'pgsql, mysql and sqlite drivers do), or assert on the callbacks by committing a real transaction',
            context: 'Running after-commit callbacks queued inside a transaction that is never committed (a '
                . 'RefreshDatabase test)',
            message: "Connection '$connectionClass' cannot run pending after-commit callbacks",
        ));
    }

    public static function invalidAttempts(
        int $attempts,
    ): self {
        return new self(
            message: "A transaction needs at least 1 attempt, $attempts attempts given",
            context: 'Calling TransactionInterface::transaction() with an attempts argument below 1',
            suggestion: 'Pass attempts: 1 (the default) to run the transaction once, or a higher number to '
                . 'retry it on a deadlock or serialization failure',
        );
    }

    public static function invalidBackoff(
        int $milliseconds,
    ): self {
        return new self(
            message: "A transaction backoff cannot be negative, $milliseconds milliseconds given",
            context: 'Calling TransactionInterface::transaction() with a negative int backoff argument',
            suggestion: 'Pass backoff: null (the default) for jittered exponential backoff, 0 to retry at once, '
                . 'a positive number of milliseconds, or a Closure that returns one',
        );
    }

    public static function invalidBackoffDelay(
        mixed $delay,
    ): self {
        $given = is_int($delay) ? "$delay milliseconds" : 'a ' . get_debug_type($delay);

        return new self(
            message: "The transaction backoff closure returned $given",
            context: 'Waiting between transaction() retry attempts with a Closure backoff',
            suggestion: 'Return a number of milliseconds of 0 or more from the backoff Closure',
        );
    }

    /**
     * @param Throwable $previous The error the database raised for the commit or savepoint operation
     */
    public static function statementFailedInTransaction(
        Throwable $previous,
    ): self {
        return new self(
            message: 'A statement failed inside this transaction, so the database aborted it and nothing was committed',
            context: 'Creating a savepoint, releasing a savepoint or committing a transaction after a statement '
                . 'failed and its exception was caught',
            suggestion: 'Roll the transaction back when a statement in it fails. To let one statement fail and keep '
                . 'the rest of the work, run it in a nested transaction() (a savepoint) and catch the exception '
                . 'outside that call',
            previous: $previous,
        );
    }

    /**
     * @param Throwable|null $previous The statement error that preceded it, when there was one
     */
    public static function endedByDatabase(
        ?Throwable $previous = null,
    ): self {
        return new self(
            message: 'The database already ended this transaction, so this statement was not sent',
            context: 'Running a statement, starting a nested transaction or committing after the database ended the '
                . 'transaction on its own: a caught deadlock, DDL (an implicit commit on MySQL and MariaDB), an '
                . 'INSERT OR ROLLBACK on SQLite, or a raw COMMIT or ROLLBACK. Work done before it may or may not '
                . 'be stored',
            suggestion: 'Roll the transaction back, or let the exception leave transaction(). Pass attempts to '
                . 'transaction() to retry a deadlock, and keep schema changes out of transactions',
            previous: $previous,
        );
    }

    public static function notInTransaction(): self
    {
        return new self(
            message: 'No active transaction',
            context: 'Attempted to commit or rollback when no transaction is active',
            suggestion: 'Call beginTransaction() before commit() or rollback()',
        );
    }
}
