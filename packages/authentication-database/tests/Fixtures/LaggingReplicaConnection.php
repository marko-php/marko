<?php

declare(strict_types=1);

namespace Marko\Authentication\Database\Tests\Fixtures;

use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Connection\PrimaryReadInterface;
use Marko\Database\Connection\StatementInterface;

/**
 * A read/write connection whose replica lags behind the primary: reads go to the replica unless they run inside
 * onPrimary(), and every write goes to the primary. The test seeds the replica's stale rows through its own
 * execute().
 */
class LaggingReplicaConnection implements ConnectionInterface, PrimaryReadInterface
{
    private bool $onPrimary = false;

    public function __construct(
        public readonly SqlitePasswordResetTokenConnection $primary,
        public readonly SqlitePasswordResetTokenConnection $replica,
    ) {}

    public function onPrimary(
        callable $callback,
    ): mixed {
        $previous = $this->onPrimary;
        $this->onPrimary = true;

        try {
            return $callback();
        } finally {
            $this->onPrimary = $previous;
        }
    }

    public function connect(): void {}

    public function disconnect(): void {}

    public function isConnected(): bool
    {
        return true;
    }

    public function query(
        string $sql,
        array $bindings = [],
    ): array {
        $source = $this->onPrimary ? $this->primary : $this->replica;

        return $source->query($sql, $bindings);
    }

    public function execute(
        string $sql,
        array $bindings = [],
    ): int {
        return $this->primary->execute($sql, $bindings);
    }

    public function prepare(
        string $sql,
    ): StatementInterface {
        return $this->primary->prepare($sql);
    }

    public function lastInsertId(): int
    {
        return $this->primary->lastInsertId();
    }

    public function driverName(): string
    {
        return $this->primary->driverName();
    }

    public function supportsReturning(): bool
    {
        return $this->primary->supportsReturning();
    }

    public function quoteIdentifier(
        string $identifier,
    ): string {
        return $this->primary->quoteIdentifier($identifier);
    }
}
