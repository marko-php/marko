<?php

declare(strict_types=1);

namespace Marko\Mcp\Tools\Runtime\Adapters;

use Marko\Config\ConfigRepositoryInterface;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Core\Path\ProjectPaths;
use Marko\Database\Config\DatabaseConfig;
use Marko\Database\Config\DatabaseTimezoneConfig;
use Marko\Database\Connection\ConnectionFactoryInterface;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Exceptions\ConfigurationException;
use Marko\Mcp\Exceptions\McpException;
use ReflectionException;
use SensitiveParameter;
use TypeError;

/**
 * Builds the dedicated connection the query_database tool runs on when `mcp.database.connection` is set.
 *
 * The connection is built by the installed driver's ConnectionFactoryInterface and is lazy: nothing connects
 * here, and nothing is registered in the container, so the app keeps its own ConnectionInterface.
 */
readonly class QueryConnectionFactory
{
    public function __construct(
        private ConnectionFactoryInterface $connectionFactory,
        private ConfigRepositoryInterface $configRepository,
        private ProjectPaths $projectPaths,
    ) {}

    /**
     * @param mixed $settings The `mcp.database.connection` setting; holds the password, so it stays out of stack traces
     *
     * @throws ConfigNotFoundException|McpException|ReflectionException
     */
    public function make(
        #[SensitiveParameter] mixed $settings,
    ): ConnectionInterface {
        if (
            !is_array($settings)
            || $settings === []
        ) {
            throw McpException::invalidQueryConnection(
                'it must be an array of connection settings, or null to use the app connection',
            );
        }

        $settings['timezone'] ??= $this->configRepository->has('database.timezone')
            ? $this->configRepository->get('database.timezone')
            : DatabaseTimezoneConfig::DEFAULT_TIMEZONE;

        try {
            $config = DatabaseConfig::fromArray($settings, $this->projectPaths->base);
        } catch (ConfigurationException|TypeError $exception) {
            // Not chained as previous: its trace holds the raw settings array, password included.
            throw McpException::invalidQueryConnection($exception->getMessage());
        }

        $connection = $this->connectionFactory->make($config);

        if ($connection->driverName() !== $config->driver) {
            throw McpException::queryConnectionDriverMismatch(
                configured: $config->driver,
                installed: $connection->driverName(),
            );
        }

        return $connection;
    }
}
