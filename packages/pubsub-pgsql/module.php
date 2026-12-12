<?php

declare(strict_types=1);

use Marko\Config\ConfigRepositoryInterface;
use Marko\Core\Container\ContainerInterface;
use Marko\PubSub\PgSql\Driver\PgSqlPublisher;
use Marko\PubSub\PgSql\Driver\PgSqlSubscriber;
use Marko\PubSub\PgSql\PgSqlPubSubConnection;
use Marko\PubSub\PublisherInterface;
use Marko\PubSub\SubscriberInterface;

return [
    'bindings' => [
        PublisherInterface::class => PgSqlPublisher::class,
        SubscriberInterface::class => PgSqlSubscriber::class,
        PgSqlPubSubConnection::class => static function (ContainerInterface $container): PgSqlPubSubConnection {
            $config = $container->get(ConfigRepositoryInterface::class);
            $optional = static function (string $key) use ($config): ?string {
                $value = $config->get(key: $key);

                return ($value === null || $value === '')
                    ? null
                    : (string) $value;
            };

            return new PgSqlPubSubConnection(
                host: $config->getString(key: 'pubsub-pgsql.host'),
                port: $config->getInt(key: 'pubsub-pgsql.port'),
                user: $optional('pubsub-pgsql.user'),
                password: $optional('pubsub-pgsql.password'),
                database: $optional('pubsub-pgsql.database'),
                sslMode: $optional('pubsub-pgsql.sslmode'),
            );
        },
    ],
];
