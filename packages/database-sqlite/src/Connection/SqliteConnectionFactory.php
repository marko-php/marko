<?php

declare(strict_types=1);

namespace Marko\Database\Sqlite\Connection;

use Marko\Core\Container\ObjectFactoryInterface;
use Marko\Core\Exceptions\ArgumentException;
use Marko\Core\Exceptions\BindingException;
use Marko\Core\Exceptions\CircularDependencyException;
use Marko\Core\Exceptions\PluginException;
use Marko\Core\Exceptions\PreferenceConflictException;
use Marko\Database\Config\DatabaseConfig;
use Marko\Database\Connection\ConnectionFactoryInterface;
use Marko\Database\Connection\ConnectionInterface;
use ReflectionException;

readonly class SqliteConnectionFactory implements ConnectionFactoryInterface
{
    public function __construct(
        private ObjectFactoryInterface $objectFactory,
    ) {}

    /**
     * @throws ArgumentException|BindingException|CircularDependencyException|PluginException|PreferenceConflictException|ReflectionException
     */
    public function make(
        DatabaseConfig $config,
    ): ConnectionInterface {
        return $this->objectFactory->make(SqliteConnection::class, [
            'config' => $config,
        ]);
    }
}
