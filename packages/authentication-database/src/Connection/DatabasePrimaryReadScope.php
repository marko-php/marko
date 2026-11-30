<?php

declare(strict_types=1);

namespace Marko\Authentication\Database\Connection;

use Marko\Authentication\Contracts\PrimaryReadScopeInterface;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Connection\PrimaryReadInterface;

/**
 * Runs the reads that validate an existing session on the primary database when the connection has replicas.
 */
readonly class DatabasePrimaryReadScope implements PrimaryReadScopeInterface
{
    public function __construct(
        private ConnectionInterface $connection,
    ) {}

    public function onPrimary(
        callable $callback,
    ): mixed {
        if (!$this->connection instanceof PrimaryReadInterface) {
            return $callback();
        }

        return $this->connection->onPrimary($callback);
    }
}
