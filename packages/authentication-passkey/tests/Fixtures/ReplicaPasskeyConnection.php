<?php

declare(strict_types=1);

namespace Marko\AuthenticationPasskey\Tests\Fixtures;

use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Connection\PrimaryReadInterface;
use Marko\Database\Connection\StatementInterface;

/**
 * A read/write split over two SQLite databases: writes and reads inside
 * onPrimary() go to the primary, every other read goes to the replica.
 */
class ReplicaPasskeyConnection implements ConnectionInterface, PrimaryReadInterface
{
    public int $primaryReads = 0;

    private bool $onPrimary = false;

    public function __construct(
        public readonly SqlitePasskeyConnection $primary = new SqlitePasskeyConnection(),
        public readonly SqlitePasskeyConnection $replica = new SqlitePasskeyConnection(),
    ) {}

    public function onPrimary(
        callable $callback,
    ): mixed {
        $this->primaryReads++;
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
        return ($this->onPrimary ? $this->primary : $this->replica)->query($sql, $bindings);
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
