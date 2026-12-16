<?php

declare(strict_types=1);

use Marko\Database\Exceptions\QueryException;
use Marko\Database\Exceptions\TransactionConflictException;
use Marko\Database\Exceptions\TransactionException;

describe('TransactionException', function (): void {
    it('explains how to handle a statement that failed inside a transaction', function (): void {
        $previous = new QueryException(
            message: 'current transaction is aborted',
            sql: 'COMMIT',
            bindings: [],
            sqlState: '25P02',
        );

        $exception = TransactionException::statementFailedInTransaction($previous);

        expect($exception->getMessage())->toBe(
            'A statement failed inside this transaction, so the database aborted it and nothing was committed',
        )
            ->and($exception->getContext())->toBe(
                'Creating a savepoint, releasing a savepoint or committing a transaction after a statement failed and its exception was caught',
            )
            ->and($exception->getSuggestion())->toBe(
                'Roll the transaction back when a statement in it fails. To let one statement fail and keep the rest of the work, run it in a nested transaction() (a savepoint) and catch the exception outside that call',
            )
            ->and($exception->getPrevious())->toBe($previous)
            ->and($exception)->not->toBeInstanceOf(TransactionConflictException::class);
    });
});
