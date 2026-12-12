<?php

declare(strict_types=1);

use Marko\Config\ConfigRepositoryInterface;
use Marko\Core\Container\ContainerInterface;
use Marko\Database\Config\DatabaseConfig;
use Marko\Database\Config\DatabaseTimezoneConfig;
use Marko\Database\Connection\ConnectionFactoryInterface;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Connection\TransactionInterface;
use Marko\Database\ReadWrite\Config\ReadWriteConnectionConfig;
use Marko\Database\ReadWrite\Connection\ReadWriteConnection;
use Marko\Database\ReadWrite\Replica\RandomReplicaSelector;
use Marko\Database\ReadWrite\Replica\ReplicaSelectorInterface;
use Marko\Database\ReadWrite\Replica\WeightedReplicaSelector;

// Shared by the closures below
$readWriteConfig = static function (ContainerInterface $container): ReadWriteConnectionConfig {
    $connections = $container->get(ConfigRepositoryInterface::class)->get('database.connections');

    return ReadWriteConnectionConfig::fromArray(['connections' => $connections]);
};

// Every node pins its session to the one top-level database.timezone (the zone DatabaseTimezoneConfig
// formats stored datetimes in), so the primary and the replicas agree. A per-node timezone is ignored.
$makeNode = static function (ContainerInterface $container, array $node): ConnectionInterface {
    $config = $container->get(ConfigRepositoryInterface::class);
    $timezone = $config->has('database.timezone') ? $config->get('database.timezone') : null;

    return $container->get(ConnectionFactoryInterface::class)->make(DatabaseConfig::fromArray([
        ...$node,
        'timezone' => $timezone ?? DatabaseTimezoneConfig::DEFAULT_TIMEZONE,
    ]));
};

return [
    'bindings' => [],
    'arguments' => [
        ReadWriteConnection::class => [
            'write' => static fn (ContainerInterface $container): ConnectionInterface => $makeNode(
                $container,
                $readWriteConfig($container)->write,
            ),
            'replicas' => static fn (ContainerInterface $container): array => array_map(
                static fn (array $node): ConnectionInterface => $makeNode($container, $node),
                $readWriteConfig($container)->reads,
            ),
            'replicaSelector' => static fn (ContainerInterface $container): ReplicaSelectorInterface => match (
                $readWriteConfig($container)->readStrategy
            ) {
                'weighted' => $container->get(WeightedReplicaSelector::class),
                default => $container->get(RandomReplicaSelector::class),
            },
        ],
        WeightedReplicaSelector::class => [
            'weights' => static fn (ContainerInterface $container): array => array_map(
                static fn (array $node): int => $node['weight'] ?? 1,
                $readWriteConfig($container)->reads,
            ),
        ],
    ],
    'boot' => function (ContainerInterface $container): void {
        $config = $container->get(ConfigRepositoryInterface::class);

        if (
            !$config->has('database.driver')
            || $config->get('database.driver') !== 'readwrite'
        ) {
            return;
        }

        $connection = $container->get(ReadWriteConnection::class);
        $container->instance(ConnectionInterface::class, $connection);
        $container->instance(TransactionInterface::class, $connection);
    },
];
