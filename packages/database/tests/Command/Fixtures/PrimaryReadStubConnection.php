<?php

declare(strict_types=1);

namespace Marko\Database\Tests\Command\Fixtures;

use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Connection\PrimaryReadInterface;
use Marko\Database\Connection\StatementInterface;
use Marko\Database\Tests\Command\Helpers;

/**
 * A connection with replicas that counts its onPrimary() calls and knows whether one is running.
 */
class PrimaryReadStubConnection implements ConnectionInterface, PrimaryReadInterface
{
    public int $primaryCalls = 0;

    public bool $onPrimary = false;

    private readonly ConnectionInterface $inner;

    public function __construct()
    {
        $this->inner = Helpers::createStubConnection();
    }

    public function onPrimary(
        callable $callback,
    ): mixed {
        $this->primaryCalls++;
        $this->onPrimary = true;

        try {
            return $callback();
        } finally {
            $this->onPrimary = false;
        }
    }

    public function connect(): void
    {
        $this->inner->connect();
    }

    public function disconnect(): void
    {
        $this->inner->disconnect();
    }

    public function isConnected(): bool
    {
        return $this->inner->isConnected();
    }

    public function query(
        string $sql,
        array $bindings = [],
    ): array {
        return $this->inner->query($sql, $bindings);
    }

    public function execute(
        string $sql,
        array $bindings = [],
    ): int {
        return $this->inner->execute($sql, $bindings);
    }

    public function prepare(
        string $sql,
    ): StatementInterface {
        return $this->inner->prepare($sql);
    }

    public function lastInsertId(): int
    {
        return $this->inner->lastInsertId();
    }

    public function driverName(): string
    {
        return $this->inner->driverName();
    }

    public function supportsReturning(): bool
    {
        return $this->inner->supportsReturning();
    }

    public function quoteIdentifier(
        string $identifier,
    ): string {
        return $this->inner->quoteIdentifier($identifier);
    }
}
