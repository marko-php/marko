<?php

declare(strict_types=1);

namespace Marko\Database\Sqlite\Connection;

use Closure;
use Marko\Database\Connection\BindableValue;
use Marko\Database\Connection\StatementInterface;
use Marko\Database\Exceptions\QueryException;
use Marko\Database\Exceptions\TransactionException;
use Marko\Database\Sqlite\Exceptions\ConnectionException;
use PDO;
use PDOException;
use PDOStatement;

readonly class SqliteStatement implements StatementInterface
{
    public function __construct(
        private PDOStatement $statement,
        private SqliteExceptionTranslator $exceptionTranslator = new SqliteExceptionTranslator(),
        private ?Closure $beforeExecute = null,
    ) {}

    /**
     * @param array<int|string, mixed> $bindings
     *
     * @throws ConnectionException|QueryException|TransactionException
     */
    public function execute(
        array $bindings = [],
    ): bool {
        if ($this->beforeExecute !== null) {
            ($this->beforeExecute)();
        }

        $this->assertBindable($bindings);

        try {
            return $this->statement->execute($bindings);
        } catch (PDOException $e) {
            throw $this->exceptionTranslator->translate($e, $this->statement->queryString, $bindings);
        }
    }

    /**
     * @param array<int|string, mixed> $bindings
     *
     * @throws ConnectionException
     */
    private function assertBindable(
        array $bindings,
    ): void {
        foreach ($bindings as $key => $value) {
            if (!BindableValue::accepts($value)) {
                throw ConnectionException::unbindableValue(parameter: is_int($key) ? $key + 1 : $key, value: $value);
            }
        }
    }

    public function fetchAll(): array
    {
        return $this->statement->fetchAll(PDO::FETCH_ASSOC);
    }

    public function fetch(): ?array
    {
        $row = $this->statement->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function rowCount(): int
    {
        return $this->statement->rowCount();
    }
}
