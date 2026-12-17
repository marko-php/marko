<?php

declare(strict_types=1);

namespace Marko\Database\PgSql\Testing;

use Marko\Core\Environment\AppEnvironment;
use Marko\Core\Exceptions\ArgumentException;
use Marko\Core\Exceptions\BindingException;
use Marko\Core\Exceptions\CircularDependencyException;
use Marko\Core\Exceptions\PluginException;
use Marko\Core\Exceptions\PreferenceConflictException;
use Marko\Database\Config\DatabaseConfig;
use Marko\Database\Connection\ConnectionFactoryInterface;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\PgSql\Sql\PgSqlIdentifier;
use Marko\Database\Testing\AbstractDatabaseCreator;
use ReflectionException;

/**
 * Creates a PostgreSQL database through the maintenance database `postgres`, which exists on every server.
 */
readonly class PgSqlDatabaseCreator extends AbstractDatabaseCreator
{
    private const string MAINTENANCE_DATABASE = 'postgres';

    public function __construct(
        AppEnvironment $appEnvironment,
        private ConnectionFactoryInterface $connectionFactory,
    ) {
        parent::__construct($appEnvironment);
    }

    /**
     * @throws ArgumentException|BindingException|CircularDependencyException|PluginException|PreferenceConflictException|ReflectionException
     */
    protected function exists(
        DatabaseConfig $config,
    ): bool {
        $connection = $this->maintenanceConnection($config);

        try {
            return $connection->query('SELECT 1 FROM pg_database WHERE datname = ?', [$config->database]) !== [];
        } finally {
            $connection->disconnect();
        }
    }

    /**
     * @throws ArgumentException|BindingException|CircularDependencyException|PluginException|PreferenceConflictException|ReflectionException
     */
    protected function create(
        DatabaseConfig $config,
    ): void {
        $connection = $this->maintenanceConnection($config);

        try {
            $connection->execute('CREATE DATABASE ' . PgSqlIdentifier::quoteWhole($config->database));
        } finally {
            $connection->disconnect();
        }
    }

    /**
     * @throws ArgumentException|BindingException|CircularDependencyException|PluginException|PreferenceConflictException|ReflectionException
     */
    private function maintenanceConnection(
        DatabaseConfig $config,
    ): ConnectionInterface {
        return $this->connectionFactory->make($config->withDatabase(self::MAINTENANCE_DATABASE));
    }
}
