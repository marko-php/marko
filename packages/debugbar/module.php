<?php

declare(strict_types=1);

use Marko\Config\ConfigRepositoryInterface;
use Marko\Debugbar\Debugbar;
use Marko\Debugbar\Plugins\DatabaseConnectionPlugin;
use Marko\Debugbar\Plugins\LoggerPlugin;
use Marko\Debugbar\Plugins\ViewPlugin;
use Marko\Debugbar\Storage\DebugbarStorage;
use Marko\Routing\Exceptions\TrustedProxyException;

return [
    'singletons' => [
        Debugbar::class,
        DebugbarStorage::class,
        DatabaseConnectionPlugin::class,
        LoggerPlugin::class,
        ViewPlugin::class,
    ],
    // The proxy list moved to routing.trusted_proxies. An app that still lists proxies here would
    // start without them and the gate would refuse every proxied visitor, so it must not boot.
    'boot' => static function (Debugbar $debugbar, ConfigRepositoryInterface $config): void {
        if (
            $config->has('debugbar.route.trusted_proxies')
            && $config->get('debugbar.route.trusted_proxies') !== []
        ) {
            throw TrustedProxyException::movedKey('debugbar.route.trusted_proxies');
        }

        $debugbar->boot();
    },
];
