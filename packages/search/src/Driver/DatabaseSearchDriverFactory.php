<?php

declare(strict_types=1);

namespace Marko\Search\Driver;

use Marko\Core\Container\ObjectFactoryInterface;
use Marko\Core\Exceptions\ArgumentException;
use Marko\Core\Exceptions\BindingException;
use Marko\Core\Exceptions\CircularDependencyException;
use Marko\Core\Exceptions\PluginException;
use Marko\Core\Exceptions\PreferenceConflictException;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Search\Config\SearchConfig;
use Marko\Search\Contracts\SearchableInterface;
use Marko\Search\Contracts\SearchDriverFactoryInterface;
use Marko\Search\Contracts\SearchInterface;
use ReflectionException;

readonly class DatabaseSearchDriverFactory implements SearchDriverFactoryInterface
{
    public function __construct(
        private ConnectionInterface $connection,
        private SearchConfig $config,
        private ObjectFactoryInterface $objectFactory,
    ) {}

    /**
     * @throws ArgumentException|BindingException|CircularDependencyException|PluginException|PreferenceConflictException|ReflectionException
     */
    public function create(
        string $tableName,
        SearchableInterface $searchable,
    ): SearchInterface {
        return $this->objectFactory->make(DatabaseSearchDriver::class, [
            'connection' => $this->connection,
            'tableName' => $tableName,
            'searchable' => $searchable,
            'config' => $this->config,
        ]);
    }
}
