<?php

declare(strict_types=1);

use Marko\Broadcasting\Amphp\AmphpBroadcastingConfig;
use Marko\Broadcasting\Amphp\Driver\AmphpBroadcaster;
use Marko\Broadcasting\BroadcasterInterface;
use Marko\Config\ConfigRepositoryInterface;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Time\Durations;

return [
    'bindings' => [
        BroadcasterInterface::class => AmphpBroadcaster::class,
        AmphpBroadcastingConfig::class => static function (ContainerInterface $container): AmphpBroadcastingConfig {
            $config = $container->get(ConfigRepositoryInterface::class);

            return new AmphpBroadcastingConfig(
                $config->getString(key: 'broadcasting-amphp.host'),
                $config->getInt(key: 'broadcasting-amphp.port'),
                $config->getString(key: 'broadcasting-amphp.path'),
                $config->getString(key: 'broadcasting-amphp.health_path'),
                $config->getBool(key: 'broadcasting-amphp.health_detail'),
                $config->getString(key: 'broadcasting-amphp.health_secret'),
                $config->getString(key: 'broadcasting-amphp.public_url'),
                $config->getString(key: 'broadcasting-amphp.channel_prefix'),
                $config->getString(key: 'broadcasting-amphp.app_key'),
                Durations::ofSeconds(
                    $config->getInt(key: 'broadcasting-amphp.heartbeat'),
                    'broadcasting-amphp.heartbeat',
                ),
                $config->getInt(key: 'broadcasting-amphp.replay_buffer'),
                Durations::ofSeconds(
                    $config->getInt(key: 'broadcasting-amphp.replay_ttl'),
                    'broadcasting-amphp.replay_ttl',
                ),
                $config->getInt(key: 'broadcasting-amphp.max_connections'),
                $config->getInt(key: 'broadcasting-amphp.max_connections_per_ip'),
                array_values(array_map(
                    strval(...),
                    $config->getArray(key: 'broadcasting-amphp.allowed_origins'),
                )),
                array_values(array_filter(
                    array_map(strval(...), $config->getArray(key: 'broadcasting-amphp.trusted_proxies')),
                    fn (string $proxy): bool => $proxy !== '',
                )),
                Durations::ofSeconds(
                    $config->getInt(key: 'broadcasting-amphp.token_ttl'),
                    'broadcasting-amphp.token_ttl',
                ),
                Durations::ofSeconds(
                    $config->getInt(key: 'broadcasting-amphp.log_interval'),
                    'broadcasting-amphp.log_interval',
                ),
                Durations::ofSeconds(
                    $config->getInt(key: 'broadcasting-amphp.idle_timeout'),
                    'broadcasting-amphp.idle_timeout',
                ),
            );
        },
    ],
    'singletons' => [
        AmphpBroadcastingConfig::class,
    ],
];
