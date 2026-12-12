<?php

declare(strict_types=1);

namespace Marko\Database\PgSql\Connection;

use Marko\Core\Container\ObjectFactoryInterface;
use Marko\Core\Exceptions\ArgumentException;
use Marko\Core\Exceptions\BindingException;
use Marko\Core\Exceptions\CircularDependencyException;
use Marko\Core\Exceptions\PluginException;
use Marko\Core\Exceptions\PreferenceConflictException;
use Marko\Database\Config\DatabaseConfig;
use Marko\Database\Connection\ConnectionFactoryInterface;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Connection\TransactionBackoff;
use ReflectionException;

readonly class PgSqlConnectionFactory implements ConnectionFactoryInterface
{
    public function __construct(
        private ObjectFactoryInterface $objectFactory,
        private string $charset = 'utf8',
        private TransactionBackoff $transactionBackoff = new TransactionBackoff(),
    ) {}

    /**
     * @throws ArgumentException|BindingException|CircularDependencyException|PluginException|PreferenceConflictException|ReflectionException
     */
    public function make(
        DatabaseConfig $config,
    ): ConnectionInterface {
        return $this->objectFactory->make(PgSqlConnection::class, [
            'config' => $config,
            'charset' => $this->charset,
            'transactionBackoff' => $this->transactionBackoff,
        ]);
    }
}
