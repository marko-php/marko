<?php

declare(strict_types=1);

namespace Marko\Database\Sqlite\Query;

use Marko\Core\Container\ObjectFactoryInterface;
use Marko\Core\Exceptions\ArgumentException;
use Marko\Core\Exceptions\BindingException;
use Marko\Core\Exceptions\CircularDependencyException;
use Marko\Core\Exceptions\PluginException;
use Marko\Core\Exceptions\PreferenceConflictException;
use Marko\Database\Config\DatabaseTimezoneConfig;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Query\QueryBuilderFactoryInterface;
use Marko\Database\Query\QueryBuilderInterface;
use ReflectionException;

readonly class SqliteQueryBuilderFactory implements QueryBuilderFactoryInterface
{
    public function __construct(
        private ConnectionInterface $connection,
        private ObjectFactoryInterface $objectFactory,
        private ?DatabaseTimezoneConfig $databaseTimezoneConfig = null,
    ) {}

    /**
     * @throws ArgumentException|BindingException|CircularDependencyException|PluginException|PreferenceConflictException|ReflectionException
     */
    public function create(): QueryBuilderInterface
    {
        return $this->objectFactory->make(SqliteQueryBuilder::class, [
            'connection' => $this->connection,
            'queryBuilderFactory' => $this,
            'databaseTimezoneConfig' => $this->databaseTimezoneConfig,
        ]);
    }
}
