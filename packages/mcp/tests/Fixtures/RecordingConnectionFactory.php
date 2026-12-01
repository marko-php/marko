<?php

declare(strict_types=1);

namespace Marko\Mcp\Tests\Fixtures;

use Marko\Database\Config\DatabaseConfig;
use Marko\Database\Connection\ConnectionFactoryInterface;
use Marko\Database\Connection\ConnectionInterface;

/**
 * A ConnectionFactoryInterface that records the DatabaseConfig it was asked to build and returns a
 * RecordingConnection reporting a chosen driver, so tests can check what the factory was given.
 */
class RecordingConnectionFactory implements ConnectionFactoryInterface
{
    public ?DatabaseConfig $config = null;

    public ?RecordingConnection $connection = null;

    public function __construct(
        private readonly string $driver = 'pgsql',
    ) {}

    public function make(
        DatabaseConfig $config,
    ): ConnectionInterface {
        $this->config = $config;
        $this->connection = new RecordingConnection($this->driver);

        return $this->connection;
    }
}
