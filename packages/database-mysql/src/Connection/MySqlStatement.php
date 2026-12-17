<?php

declare(strict_types=1);

namespace Marko\Database\MySql\Connection;

use Closure;
use Marko\Database\Connection\StatementInterface;
use Marko\Database\Exceptions\LostConnectionException;
use Marko\Database\Exceptions\QueryException;
use Marko\Database\Exceptions\TransactionException;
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
     * @throws QueryException|TransactionException
     */
    public function execute(
        array $bindings = [],
    ): bool {
        if ($this->beforeExecute !== null) {
            ($this->beforeExecute)();
        }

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
