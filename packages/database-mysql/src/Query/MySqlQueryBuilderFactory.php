<?php

declare(strict_types=1);

namespace Marko\Database\MySql\Query;

use Marko\Core\Container\ObjectFactoryInterface;
use Marko\Core\Exceptions\ArgumentException;
use Marko\Core\Exceptions\BindingException;
use Marko\Core\Exceptions\CircularDependencyException;
use Marko\Core\Exceptions\PluginException;
use Marko\Core\Exceptions\PreferenceConflictException;
use Marko\Database\Config\DatabaseTimezoneConfig;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\MySql\Connection\MySqlServer;
use Marko\Database\Query\QueryBuilderFactoryInterface;
use Marko\Database\Query\QueryBuilderInterface;
use ReflectionException;

readonly class MySqlQueryBuilderFactory implements QueryBuilderFactoryInterface
{
    private MySqlServer $server;

    /**
     * @param MySqlServer|null $server The shared server check, passed to every builder; built from $connection
     *     when omitted
     * @param DatabaseTimezoneConfig|null $databaseTimezoneConfig The timezone dates are written in, passed to every
     *     builder; UTC when omitted
     */
    public function __construct(
        private ConnectionInterface $connection,
        private ObjectFactoryInterface $objectFactory,
        ?MySqlServer $server = null,
        private ?DatabaseTimezoneConfig $databaseTimezoneConfig = null,
    ) {
        $this->server = $server ?? new MySqlServer($connection);
    }

    /**
     * @throws ArgumentException|BindingException|CircularDependencyException|PluginException|PreferenceConflictException|ReflectionException
     */
    public function create(): QueryBuilderInterface
    {
        return $this->objectFactory->make(MySqlQueryBuilder::class, [
            'connection' => $this->connection,
            'server' => $this->server,
            'queryBuilderFactory' => $this,
            'databaseTimezoneConfig' => $this->databaseTimezoneConfig,
        ]);
    }
}
