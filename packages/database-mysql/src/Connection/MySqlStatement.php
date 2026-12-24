<?php

declare(strict_types=1);

namespace Marko\Database\MySql\Connection;

use Closure;
use Marko\Database\Connection\BindableValue;
use Marko\Database\Connection\StatementInterface;
use Marko\Database\Exceptions\LostConnectionException;
use Marko\Database\Exceptions\QueryException;
use Marko\Database\Exceptions\TransactionException;
use Marko\Database\MySql\Exceptions\ConnectionException;
use PDO;
use PDOException;
use PDOStatement;

readonly class MySqlStatement implements StatementInterface
{
    public function __construct(
        private PDOStatement $statement,
        private MySqlExceptionTranslator $exceptionTranslator = new MySqlExceptionTranslator(),
        private ?Closure $connectionLost = null,
        private ?Closure $beforeExecute = null,
        private ?Closure $statementFailed = null,
    ) {}

    /**
     * @param array<mixed> $bindings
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
            $translated = $this->exceptionTranslator->translate($e, $this->statement->queryString, $bindings);

            if ($translated instanceof LostConnectionException) {
                if ($this->connectionLost !== null) {
                    ($this->connectionLost)();
                }
            } elseif ($this->statementFailed !== null) {
                ($this->statementFailed)($translated);
            }

            throw $translated;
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
