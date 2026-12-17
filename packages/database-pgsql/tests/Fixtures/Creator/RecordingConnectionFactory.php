<?php

declare(strict_types=1);

namespace Marko\Database\PgSql\Tests\Fixtures\Creator;

use Marko\Database\Config\DatabaseConfig;
use Marko\Database\Connection\ConnectionFactoryInterface;
use Marko\Database\Connection\ConnectionInterface;

/**
 * A ConnectionFactoryInterface that records the DatabaseConfig it was given and hands out one
 * RecordingConnection.
 */
class RecordingConnectionFactory implements ConnectionFactoryInterface
{
    public ?DatabaseConfig $config = null;

    public function __construct(
        public readonly RecordingConnection $connection = new RecordingConnection(),
    ) {}

    public function make(
        DatabaseConfig $config,
    ): ConnectionInterface {
        $this->config = $config;

        return $this->connection;
    }
}
