<?php

declare(strict_types=1);

namespace Marko\Database\PgSql\Tests\Connection;

use Closure;
use Marko\Database\Config\DatabaseConfig;
use Marko\Database\Exceptions\QueryException;
use Marko\Database\Exceptions\TransactionException;
use Marko\Database\PgSql\Connection\PgSqlConnection;
use Marko\Database\PgSql\Tests\Fixtures\LostConnection\LossyPdo;
use Marko\Database\PgSql\Tests\Fixtures\LostConnection\LossyPgSqlConnection;
use PDO;
use PDOException;

/**
 * @param array<int, Closure(LossyPdo): void> $scripts One script per PDO, in the order they are created
 */
function makeAbortedCommitConnection(
    array $scripts = [],
): LossyPgSqlConnection {
    return new LossyPgSqlConnection(
        DatabaseConfig::fromArray([
            'driver' => 'pgsql',
            'host' => 'localhost',
            'port' => 5432,
            'database' => 'test',
            'username' => 'test',
            'password' => 'test',
        ]),
        $scripts,
    );
}

/**
 * A PgSqlConnection over a SQLite PDO that records exactly what reaches exec() and whether commit() was called.
 *
 * @param list<string> $statements
 */
function makeRawRecordingPgSqlConnection(
    array &$statements,
): PgSqlConnection {
    return new class (
        DatabaseConfig::fromArray([
            'driver' => 'pgsql',
            'host' => 'localhost',
            'port' => 5432,
            'database' => 'test',
            'username' => 'test',
            'password' => 'test',
        ]),
        $statements,
    ) extends PgSqlConnection
    {
        /**
         * @param list<string> $statements
         */
        public function __construct(
            DatabaseConfig $config,
            private array &$statements,
        ) {
            parent::__construct($config);
        }

        protected function createPdo(
            string $dsn,
            string $username,
            string $password,
            array $options,
        ): PDO {
            return new class ($this->statements) extends PDO
            {
                /**
                 * @param list<string> $statements
                 */
                public function __construct(
                    /** @noinspection PhpPropertyOnlyWrittenInspection - Reference property modifies external variable */
                    private array &$statements,
                ) {
                    parent::__construct('sqlite::memory:');
                }

                public function exec(
                    string $statement,
                ): int|false {
                    $this->statements[] = $statement;

                    return str_starts_with($statement, 'SET ') ? 0 : parent::exec($statement);
                }

                public function commit(): bool
                {
                    $this->statements[] = 'PDO::commit()';

                    return parent::commit();
                }
            };
        }
    };
}

describe('PgSqlConnection aborted transactions', function (): void {
    it('sends the outermost commit with a probe that fails on an aborted transaction', function (): void {
        $statements = [];
        $connection = makeRawRecordingPgSqlConnection($statements);
        $connection->beginTransaction();
        $connection->commit();

        expect(array_values(array_filter($statements, fn (string $s) => !str_starts_with($s, 'SET '))))
            ->toBe(['SELECT 1; COMMIT']);
    });

    it('throws the aborted transaction exception when the commit fails with 25P02', function (): void {
        $connection = makeAbortedCommitConnection([
            fn (LossyPdo $pdo) => $pdo->commitFailures = [LossyPdo::abortedTransaction()],
        ]);
        $log = [];
        $connection->beginTransaction();
        $connection->afterRollback(function () use (&$log): void {
            $log[] = 'rollback';
        });
        $connection->afterCommit(function () use (&$log): void {
            $log[] = 'commit';
        });

        $exception = null;

        try {
            $connection->commit();
        } catch (TransactionException $e) {
            $exception = $e;
        }

        $previous = $exception?->getPrevious();

        expect($exception)->toBeInstanceOf(TransactionException::class)
            ->and($previous)->toBeInstanceOf(QueryException::class)
            ->and($previous?->sqlState())->toBe('25P02')
            ->and($connection->transactionLevel())->toBe(0)
            ->and($log)->toBe(['rollback'])
            ->and($connection->pdos[0]->statements)->toBe(['BEGIN', 'COMMIT', 'ROLLBACK']);
    });

    it('closes the level when rolling back an aborted transaction fails', function (): void {
        $lost = makeAbortedCommitConnection([
            fn (LossyPdo $pdo) => $pdo->commitFailures = [LossyPdo::abortedTransaction()],
        ]);
        $lost->beginTransaction();
        $lost->pdos[0]->rollbackFailures = [LossyPdo::lostConnection()];

        expect(fn () => $lost->commit())->toThrow(TransactionException::class)
            ->and($lost->transactionLevel())->toBe(0)
            ->and($lost->isConnected())->toBeFalse()
            ->and($lost->query('SELECT 1 AS n'))->toBe([['n' => 1]])
            ->and($lost->pdos)->toHaveCount(2);

        $failing = makeAbortedCommitConnection([
            fn (LossyPdo $pdo) => $pdo->commitFailures = [LossyPdo::abortedTransaction()],
        ]);
        $failing->beginTransaction();
        $failing->pdos[0]->rollbackFailures = [LossyPdo::syntaxError()];
        $caught = null;

        try {
            $failing->commit();
        } catch (PDOException) {
            $caught = 'raw PDOException';
        } catch (QueryException $e) {
            $caught = $e;
        }

        expect($caught)->toBeInstanceOf(QueryException::class)
            ->and($failing->transactionLevel())->toBe(0);
    });

    it('rolls back to the savepoint when releasing it fails with 25P02', function (): void {
        $connection = makeAbortedCommitConnection([
            fn (LossyPdo $pdo) => $pdo->execFailures = ['RELEASE SAVEPOINT' => LossyPdo::abortedTransaction()],
        ]);
        $log = [];
        $connection->beginTransaction();
        $connection->afterRollback(function () use (&$log): void {
            $log[] = 'outer rollback';
        });
        $connection->beginTransaction();
        $connection->afterRollback(function () use (&$log): void {
            $log[] = 'inner rollback';
        });

        expect(fn () => $connection->commit())->toThrow(TransactionException::class)
            ->and($connection->transactionLevel())->toBe(1)
            ->and($log)->toBe(['inner rollback'])
            ->and($connection->pdos[0]->statements)->toBe([
                'BEGIN',
                'SAVEPOINT marko_sp_1',
                'RELEASE SAVEPOINT marko_sp_1',
                'ROLLBACK TO SAVEPOINT marko_sp_1',
            ]);

        $connection->commit();

        expect($connection->transactionLevel())->toBe(0);
    });

    it('throws the aborted transaction exception when starting a savepoint fails with 25P02', function (): void {
        $connection = makeAbortedCommitConnection([
            fn (LossyPdo $pdo) => $pdo->execFailures = ['SAVEPOINT' => LossyPdo::abortedTransaction()],
        ]);
        $connection->beginTransaction();

        $exception = null;

        try {
            $connection->beginTransaction();
        } catch (TransactionException $e) {
            $exception = $e;
        }

        $previous = $exception?->getPrevious();

        expect($exception)->toBeInstanceOf(TransactionException::class)
            ->and($previous)->toBeInstanceOf(QueryException::class)
            ->and($previous?->sqlState())->toBe('25P02')
            ->and($connection->transactionLevel())->toBe(1);

        $connection->rollback();

        expect($connection->transactionLevel())->toBe(0);
    });
});
