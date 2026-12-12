<?php

declare(strict_types=1);

use Marko\Config\ConfigRepositoryInterface;
use Marko\Core\Container\ContainerInterface;
use Marko\PubSub\PublisherInterface;
use Marko\PubSub\Redis\Driver\RedisPublisher;
use Marko\PubSub\Redis\Driver\RedisSubscriber;
use Marko\PubSub\Redis\RedisPubSubConnection;
use Marko\PubSub\SubscriberInterface;

return [
    'bindings' => [
        PublisherInterface::class => RedisPublisher::class,
        SubscriberInterface::class => RedisSubscriber::class,
    ],
    'arguments' => [
        RedisPubSubConnection::class => [
            'host' => fn (ContainerInterface $container): string => $container
                ->get(ConfigRepositoryInterface::class)
                ->getString(key: 'pubsub-redis.host'),
            'port' => fn (ContainerInterface $container): int => $container
                ->get(ConfigRepositoryInterface::class)
                ->getInt(key: 'pubsub-redis.port'),
            'password' => function (ContainerInterface $container): ?string {
                $password = $container
                    ->get(ConfigRepositoryInterface::class)
                    ->get(key: 'pubsub-redis.password');

                return ($password === null || $password === '')
                    ? null
                    : (string) $password;
            },
            'database' => fn (ContainerInterface $container): int => $container
                ->get(ConfigRepositoryInterface::class)
                ->getInt(key: 'pubsub-redis.database'),
            'prefix' => fn (ContainerInterface $container): string => $container
                ->get(ConfigRepositoryInterface::class)
                ->getString(key: 'pubsub.prefix'),
            'scheme' => fn (ContainerInterface $container): string => $container
                ->get(ConfigRepositoryInterface::class)
                ->getString(key: 'pubsub-redis.scheme'),
        ],
    ],
    'singletons' => [
        RedisPubSubConnection::class,
        // One subscriber per process: all of its subscriptions share one Redis connection
        SubscriberInterface::class,
    ],
];
