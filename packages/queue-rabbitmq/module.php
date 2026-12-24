<?php

declare(strict_types=1);

use Marko\Config\ConfigRepositoryInterface;
use Marko\Core\Container\ContainerInterface;
use Marko\Queue\FailedJobRepositoryInterface;
use Marko\Queue\QueueConfig;
use Marko\Queue\QueueInterface;
use Marko\Queue\Rabbitmq\Exceptions\RabbitmqException;
use Marko\Queue\Rabbitmq\Exchange\ExchangeConfig;
use Marko\Queue\Rabbitmq\Exchange\ExchangeType;
use Marko\Queue\Rabbitmq\RabbitmqConnection;
use Marko\Queue\Rabbitmq\RabbitmqFailedJobRepository;
use Marko\Queue\Rabbitmq\RabbitmqQueue;

return [
    'bindings' => [
        QueueInterface::class => RabbitmqQueue::class,
        FailedJobRepositoryInterface::class => RabbitmqFailedJobRepository::class,
        ExchangeConfig::class => static function (ContainerInterface $container): ExchangeConfig {
            $config = $container->get(ConfigRepositoryInterface::class);
            $type = $config->getString(key: 'queue-rabbitmq.exchange.type');

            return new ExchangeConfig(
                $config->getString(key: 'queue-rabbitmq.exchange.name'),
                ExchangeType::tryFrom($type) ?? throw RabbitmqException::invalidExchangeType(
                    type: $type,
                    validTypes: array_map(
                        static fn (ExchangeType $case): string => $case->value,
                        ExchangeType::cases(),
                    ),
                ),
                $config->getBool(key: 'queue-rabbitmq.exchange.durable'),
                $config->getBool(key: 'queue-rabbitmq.exchange.auto_delete'),
            );
        },
    ],
    'arguments' => [
        RabbitmqConnection::class => [
            'host' => fn (ContainerInterface $container): string => $container
                ->get(ConfigRepositoryInterface::class)
                ->getString(key: 'queue-rabbitmq.host'),
            'port' => fn (ContainerInterface $container): int => $container
                ->get(ConfigRepositoryInterface::class)
                ->getInt(key: 'queue-rabbitmq.port'),
            'user' => fn (ContainerInterface $container): string => $container
                ->get(ConfigRepositoryInterface::class)
                ->getString(key: 'queue-rabbitmq.user'),
            'password' => fn (ContainerInterface $container): string => $container
                ->get(ConfigRepositoryInterface::class)
                ->getString(key: 'queue-rabbitmq.password'),
            'vhost' => fn (ContainerInterface $container): string => $container
                ->get(ConfigRepositoryInterface::class)
                ->getString(key: 'queue-rabbitmq.vhost'),
            'tlsOptions' => function (ContainerInterface $container): ?array {
                $config = $container->get(ConfigRepositoryInterface::class);

                return $config->get(key: 'queue-rabbitmq.tls') === null
                    ? null
                    : $config->getArray(key: 'queue-rabbitmq.tls');
            },
        ],
        RabbitmqQueue::class => [
            'defaultQueue' => fn (ContainerInterface $container): string => $container->get(
                QueueConfig::class,
            )->queue(),
        ],
    ],
    'singletons' => [
        RabbitmqConnection::class,
    ],
];
