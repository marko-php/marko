<?php

declare(strict_types=1);

namespace Marko\Database\PgSql\Tests\Integration;

use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Connection\TransactionInterface;
use Marko\Database\Exceptions\QueryException;
use Marko\Database\Exceptions\TransactionConflictException;
use Marko\Database\Exceptions\TransactionException;
use Marko\Database\Exceptions\UniqueConstraintViolationException;
use Marko\Database\PgSql\Connection\PgSqlConnection;
use Marko\Database\PgSql\Tests\Fixtures\IntegrationDatabase;
use Marko\Database\PgSql\Tests\Fixtures\SharedConnection\Account;
use Marko\Database\PgSql\Tests\Fixtures\SharedConnection\AccountRepository;
use Marko\Database\PgSql\Tests\Fixtures\SharedConnection\SharedConnectionContainer;
use Throwable;

/*
 * A statement that fails inside a PostgreSQL transaction aborts it: the server
 * turns the final COMMIT into a rollback and PDO::commit() still returns true.
 * These tests run against a real PostgreSQL server (same MARKO_TEST_PGSQL_*
 * variables as TransactionPrimitivesTest, skipped when unset). Creates and
 * drops the aborted_items table. Part of the integration-services group.
 */

/**
 * @return list<string>
 */
function pgsqlAbortedNames(
    PgSqlConnection $connection,
): array {
    return array_column($connection->query('SELECT name FROM aborted_items ORDER BY id'), 'name');
}

function pgsqlAbortedInsert(
    PgSqlConnection $connection,
    int $id,
    string $name,
): void {
    $connection->execute('INSERT INTO aborted_items (id, name) VALUES (?, ?)', [$id, $name]);
}

/**
 * Run a statement that fails (division by zero) and swallow the exception, which leaves the PostgreSQL
 * transaction aborted.
 */
function pgsqlAbortedSwallowFailure(
    ConnectionInterface $connection,
): void {
    try {
        $connection->query('SELECT 1/0');
    } catch (Throwable) {
        // Swallowed on purpose: the transaction is now aborted
    }
}

pest()->group('integration-services');

beforeEach(function (): void {
    $config = IntegrationDatabase::config();

    if ($config === null) {
        $this->markTestSkipped(IntegrationDatabase::SKIP_REASON);
    }

    $this->connection = new PgSqlConnection($config);
    $this->contender = new PgSqlConnection($config);
    $this->connection->execute('DROP TABLE IF EXISTS aborted_items');
    $this->connection->execute('CREATE TABLE aborted_items (id INT PRIMARY KEY, name VARCHAR(255) NOT NULL)');
});

afterEach(function (): void {
    if (isset($this->connection)) {
        $this->contender->disconnect();
        $this->connection->reset();
        $this->connection->execute('DROP TABLE IF EXISTS aborted_items, shared_accounts');
        $this->connection->disconnect();
    }
});

describe('PostgreSQL aborted transactions', function (): void {
    it('throws when transaction() commits after a statement in it failed', function (): void {
        $exception = null;

        try {
            $this->connection->transaction(function (): void {
                pgsqlAbortedInsert($this->connection, 1, 'first');
                pgsqlAbortedSwallowFailure($this->connection);
            });
        } catch (TransactionException $e) {
            $exception = $e;
        }

        expect($exception)->toBeInstanceOf(TransactionException::class)
            ->and($exception->getMessage())->toBe(
                'A statement failed inside this transaction, so the database aborted it and nothing was committed',
            )
            ->and(pgsqlAbortedNames($this->contender))->toBeEmpty();
    });

    it('throws when commit() is called after a statement in the transaction failed', function (): void {
        $this->connection->beginTransaction();
        pgsqlAbortedInsert($this->connection, 1, 'first');
        pgsqlAbortedSwallowFailure($this->connection);

        expect(fn () => $this->connection->commit())->toThrow(TransactionException::class)
            ->and(pgsqlAbortedNames($this->contender))->toBeEmpty();
    });

    it('keeps the 25P02 error when starting a savepoint in an aborted transaction', function (): void {
        $this->connection->beginTransaction();
        pgsqlAbortedSwallowFailure($this->connection);

        expect(fn () => $this->connection->transaction(fn () => null))
            ->toThrow(function (TransactionException $exception): void {
                $previous = $exception->getPrevious();

                expect($previous)->toBeInstanceOf(QueryException::class)
                    ->and($previous->sqlState())->toBe('25P02')
                    ->and($previous->sql())->toBe('SAVEPOINT marko_sp_1');
            })
            ->and($this->connection->transactionLevel())->toBe(1);
    });

    it('keeps the 25P02 error as the previous exception', function (): void {
        $previous = null;

        try {
            $this->connection->transaction(fn () => pgsqlAbortedSwallowFailure($this->connection));
        } catch (TransactionException $e) {
            $previous = $e->getPrevious();
        }

        expect($previous)->toBeInstanceOf(QueryException::class)
            ->and($previous?->sqlState())->toBe('25P02')
            ->and($previous?->sql())->toBe('COMMIT');
    });

    it(
        'runs the afterRollback callbacks and not the afterCommit callbacks of an aborted transaction',
        function (): void {
            $calls = [];

            try {
                $this->connection->transaction(function () use (&$calls): void {
                    $this->connection->afterCommit(function () use (&$calls): void {
                        $calls[] = 'commit';
                    });
                    $this->connection->afterRollback(function () use (&$calls): void {
                        $calls[] = 'rollback';
                    });
                    pgsqlAbortedSwallowFailure($this->connection);
                });
            } catch (TransactionException) {
                // Expected: the transaction was aborted
            }

            expect($calls)->toBe(['rollback']);
        },
    );

    it('restores an entity saved in an aborted transaction', function (): void {
        $this->contender->execute('DROP TABLE IF EXISTS shared_accounts, shared_audit_entries');
        $this->contender->execute('CREATE TABLE shared_accounts (id SERIAL PRIMARY KEY, name VARCHAR(255) NOT NULL)');
        $container = SharedConnectionContainer::build(IntegrationDatabase::config());
        $accounts = $container->get(AccountRepository::class);
        $connection = $accounts->exposedConnection();
        $account = new Account();
        $account->name = 'Aborted';

        try {
            $container->get(
                TransactionInterface::class,
            )->transaction(
                function () use ($accounts, $account, $connection): void {
                    $accounts->save($account);
                    pgsqlAbortedSwallowFailure($connection);
                },
            );
        } catch (TransactionException) {
            // Expected: the transaction was aborted
        }

        $rows = $this->contender->query('SELECT id FROM shared_accounts');
        $connection->reset();
        $connection->disconnect();
        $this->contender->execute('DROP TABLE IF EXISTS shared_accounts');

        expect($account->id)->toBeNull()
            ->and($rows)->toBeEmpty();
    });

    it('ends the aborted transaction so the next transaction commits', function (): void {
        $thrown = false;

        try {
            $this->connection->transaction(fn () => pgsqlAbortedSwallowFailure($this->connection));
        } catch (TransactionException) {
            $thrown = true;
        }

        $inTransaction = $this->connection->inTransaction();
        $level = $this->connection->transactionLevel();
        $this->connection->transaction(fn () => pgsqlAbortedInsert($this->connection, 2, 'next'));

        expect($thrown)->toBeTrue()
            ->and($inTransaction)->toBeFalse()
            ->and($level)->toBe(0)
            ->and(pgsqlAbortedNames($this->contender))->toBe(['next']);
    });

    it('throws when a nested transaction() ends after a statement in it failed', function (): void {
        $exception = null;

        try {
            $this->connection->transaction(function (): void {
                pgsqlAbortedInsert($this->connection, 1, 'outer');
                $this->connection->transaction(function (): void {
                    pgsqlAbortedInsert($this->connection, 2, 'inner');
                    pgsqlAbortedSwallowFailure($this->connection);
                });
            });
        } catch (TransactionException $e) {
            $exception = $e;
        }

        expect($exception)->toBeInstanceOf(TransactionException::class)
            ->and($exception?->getMessage())->toContain('A statement failed inside this transaction')
            ->and($this->connection->transactionLevel())->toBe(0)
            ->and(pgsqlAbortedNames($this->contender))->toBeEmpty();
    });

    it(
        'lets the outer transaction commit after a nested transaction() rejected its aborted savepoint',
        function (): void {
            $this->connection->transaction(function (): void {
                pgsqlAbortedInsert($this->connection, 1, 'outer');

                try {
                    $this->connection->transaction(function (): void {
                        pgsqlAbortedInsert($this->connection, 2, 'inner');
                        pgsqlAbortedSwallowFailure($this->connection);
                    });
                } catch (TransactionException) {
                    // The inner savepoint was rolled back; the outer transaction goes on
                }

                pgsqlAbortedInsert($this->connection, 3, 'outer again');
            });

            expect(pgsqlAbortedNames($this->contender))->toBe(['outer', 'outer again']);
        },
    );

    it(
        'throws at the outer commit when a statement failed in the outer level after a nested transaction() committed',
        function (): void {
            $exception = null;

            try {
                $this->connection->transaction(function (): void {
                    $this->connection->transaction(fn () => pgsqlAbortedInsert($this->connection, 1, 'inner'));
                    pgsqlAbortedSwallowFailure($this->connection);
                });
            } catch (TransactionException $e) {
                $exception = $e;
            }

            expect($exception)->toBeInstanceOf(TransactionException::class)
                ->and(pgsqlAbortedNames($this->contender))->toBeEmpty();
        },
    );

    it('does not retry an aborted transaction with attempts', function (): void {
        $runs = 0;
        $exception = null;

        try {
            $this->connection->transaction(function () use (&$runs): void {
                $runs++;
                pgsqlAbortedSwallowFailure($this->connection);
            }, attempts: 3, backoff: 0);
        } catch (TransactionException $e) {
            $exception = $e;
        }

        expect($runs)->toBe(1)
            ->and($exception)->toBeInstanceOf(TransactionException::class);
    });

    it('does not retry an aborted transaction whose swallowed failure was a conflict', function (): void {
        $runs = 0;
        $swallowed = null;
        $exception = null;

        try {
            $this->connection->transaction(function () use (&$runs, &$swallowed): void {
                $runs++;

                try {
                    $this->connection->execute(
                        "DO \$\$ BEGIN RAISE EXCEPTION 'conflict' USING ERRCODE = 'serialization_failure'; END \$\$",
                    );
                } catch (TransactionConflictException $e) {
                    $swallowed = $e;
                }
            }, attempts: 3, backoff: 0);
        } catch (TransactionException $e) {
            $exception = $e;
        }

        expect($runs)->toBe(1)
            ->and($swallowed)->toBeInstanceOf(TransactionConflictException::class)
            ->and($exception)->toBeInstanceOf(TransactionException::class)
            ->and($exception)->not->toBeInstanceOf(TransactionConflictException::class);
    });

    it('still commits after a failure caught around a nested transaction()', function (): void {
        $this->connection->transaction(function (): void {
            pgsqlAbortedInsert($this->connection, 1, 'outer');

            try {
                $this->connection->transaction(function (): void {
                    pgsqlAbortedInsert($this->connection, 2, 'inner');
                    $this->connection->query('SELECT 1/0');
                });
            } catch (QueryException) {
                // The inner savepoint was rolled back
            }
        });

        expect(pgsqlAbortedNames($this->contender))->toBe(['outer']);
    });

    it('still commits a healthy transaction and runs its afterCommit callbacks once', function (): void {
        $calls = 0;

        $this->connection->transaction(function () use (&$calls): void {
            pgsqlAbortedInsert($this->connection, 1, 'healthy');
            $this->connection->afterCommit(function () use (&$calls): void {
                $calls++;
            });
        });

        expect(pgsqlAbortedNames($this->contender))->toBe(['healthy'])
            ->and($calls)->toBe(1);
    });

    it('still reports a failing COMMIT with COMMIT as its SQL', function (): void {
        $this->connection->execute('DROP TABLE aborted_items');
        $this->connection->execute(
            'CREATE TABLE aborted_items (id INT NOT NULL, name VARCHAR(255) NOT NULL, '
            . 'CONSTRAINT aborted_items_id_unique UNIQUE (id) DEFERRABLE INITIALLY DEFERRED)',
        );
        $exception = null;

        try {
            $this->connection->transaction(function (): void {
                pgsqlAbortedInsert($this->connection, 1, 'one');
                pgsqlAbortedInsert($this->connection, 1, 'two');
            });
        } catch (UniqueConstraintViolationException $e) {
            $exception = $e;
        }

        expect($exception)->toBeInstanceOf(UniqueConstraintViolationException::class)
            ->and($exception?->sql())->toBe('COMMIT');
    });
});
