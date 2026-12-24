<?php

declare(strict_types=1);

use Marko\Broadcasting\BroadcasterInterface;
use Marko\Broadcasting\Pusher\Driver\PusherBroadcaster;
use Marko\Broadcasting\Pusher\PusherConfig;
use Marko\Config\ConfigRepositoryInterface;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Time\Durations;

return [
    'bindings' => [
        BroadcasterInterface::class => PusherBroadcaster::class,
        PusherConfig::class => static function (ContainerInterface $container): PusherConfig {
            $config = $container->get(ConfigRepositoryInterface::class);

            return new PusherConfig(
                $config->getString(key: 'broadcasting-pusher.app_id'),
                $config->getString(key: 'broadcasting-pusher.key'),
                $config->getString(key: 'broadcasting-pusher.secret'),
                $config->getString(key: 'broadcasting-pusher.cluster'),
                $config->getString(key: 'broadcasting-pusher.host'),
                $config->getInt(key: 'broadcasting-pusher.port'),
                $config->getString(key: 'broadcasting-pusher.scheme'),
                Durations::ofSeconds(
                    $config->getInt(key: 'broadcasting-pusher.timeout'),
                    'broadcasting-pusher.timeout',
                ),
            );
        },
    ],
    'singletons' => [
        PusherConfig::class,
    ],
];
