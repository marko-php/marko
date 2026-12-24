<?php

declare(strict_types=1);

use Marko\Broadcasting\BroadcasterInterface;
use Marko\Broadcasting\Mercure\Driver\MercureBroadcaster;
use Marko\Broadcasting\Mercure\MercureConfig;
use Marko\Config\ConfigRepositoryInterface;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Time\Durations;

return [
    'bindings' => [
        BroadcasterInterface::class => MercureBroadcaster::class,
        MercureConfig::class => static function (ContainerInterface $container): MercureConfig {
            $config = $container->get(ConfigRepositoryInterface::class);

            return new MercureConfig(
                $config->getString(key: 'broadcasting-mercure.hub_url'),
                $config->getString(key: 'broadcasting-mercure.public_url'),
                $config->getString(key: 'broadcasting-mercure.publisher_jwt_key'),
                $config->getString(key: 'broadcasting-mercure.publisher_jwt'),
                $config->getString(key: 'broadcasting-mercure.subscriber_jwt_key'),
                Durations::ofSeconds(
                    $config->getInt(key: 'broadcasting-mercure.subscriber_jwt_ttl'),
                    'broadcasting-mercure.subscriber_jwt_ttl',
                ),
                $config->getString(key: 'broadcasting-mercure.topic_prefix'),
                $config->getString(key: 'broadcasting-mercure.cookie_domain'),
                $config->getBool(key: 'broadcasting-mercure.cookie_secure'),
                Durations::ofSeconds(
                    $config->getInt(key: 'broadcasting-mercure.timeout'),
                    'broadcasting-mercure.timeout',
                ),
            );
        },
    ],
    'singletons' => [
        MercureConfig::class,
    ],
];
