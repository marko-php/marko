<?php

declare(strict_types=1);

use Marko\Config\ConfigRepositoryInterface;
use Marko\Core\Container\ContainerInterface;
use Marko\PubSub\PgSql\Driver\PgSqlPublisher;
use Marko\PubSub\PgSql\Driver\PgSqlSubscriber;
use Marko\PubSub\PgSql\PgSqlPubSubConnection;
use Marko\PubSub\PublisherInterface;
use Marko\PubSub\SubscriberInterface;

// An unset or empty value is not sent to libpq, which then uses its own default
$optional = static fn (string $key): Closure => static function (ContainerInterface $container) use ($key): ?string {
    $value = $container->get(ConfigRepositoryInterface::class)->get(key: $key);

    return ($value === null || $value === '')
        ? null
        : (string) $value;
};

return [
    'bindings' => [
        PublisherInterface::class => PgSqlPublisher::class,
        SubscriberInterface::class => PgSqlSubscriber::class,
    ],
    'arguments' => [
        PgSqlPubSubConnection::class => [
            'host' => fn (ContainerInterface $container): string => $container
                ->get(ConfigRepositoryInterface::class)
                ->getString(key: 'pubsub-pgsql.host'),
            'port' => fn (ContainerInterface $container): int => $container
                ->get(ConfigRepositoryInterface::class)
                ->getInt(key: 'pubsub-pgsql.port'),
            'user' => $optional('pubsub-pgsql.user'),
            'password' => $optional('pubsub-pgsql.password'),
            'database' => $optional('pubsub-pgsql.database'),
            'sslMode' => $optional('pubsub-pgsql.sslmode'),
        ],
    ],
];
