<?php

declare(strict_types=1);

namespace Marko\Queue\Tests\Fixtures;

use Marko\Core\Container\PreferenceRegistry;
use Marko\Core\Module\ModuleManifest;
use Marko\Core\Plugin\PluginArranger;
use Marko\Core\Plugin\PluginDiscovery;
use Marko\Core\Plugin\PluginRegistry;
use Marko\Queue\Plugin\JobMethodsPlugin;
use Marko\Queue\Plugin\RetryDeadlinePlugin;
use Marko\Queue\Plugin\UniqueJobPushPlugin;

/**
 * The push plugins of marko/queue, arranged by the lists its module.php ships, next to the plugins of an
 * app and of a vendor module that loads before marko/queue.
 */
class ShippedPluginOrder
{
    /**
     * @param list<class-string> $earlyVendorPlugins Without a list they run before the plugins of marko/queue
     * @param list<class-string> $appPlugins Without a list they run after the plugins of marko/queue
     */
    public static function registry(
        array $earlyVendorPlugins = [],
        array $appPlugins = [],
    ): PluginRegistry {
        $module = require dirname(__DIR__, 2) . '/module.php';
        $pluginDiscovery = new PluginDiscovery();
        $definitions = fn (array $plugins): array => array_map($pluginDiscovery->parsePluginClass(?), $plugins);

        $arrangement = new PluginArranger()->arrange(
            [
                new ModuleManifest(name: 'acme/early', version: '1.0.0', source: 'vendor'),
                new ModuleManifest(
                    name: 'marko/queue',
                    version: '1.0.0',
                    source: 'vendor',
                    plugins: $module['plugins'],
                ),
                new ModuleManifest(name: 'app/shop', version: '1.0.0', source: 'app'),
            ],
            [
                'acme/early' => $definitions($earlyVendorPlugins),
                'marko/queue' => $definitions([
                    JobMethodsPlugin::class,
                    RetryDeadlinePlugin::class,
                    UniqueJobPushPlugin::class,
                ]),
                'app/shop' => $definitions($appPlugins),
            ],
            new PreferenceRegistry(),
        );

        $registry = new PluginRegistry();
        $registry->setArrangement($arrangement);

        foreach ($arrangement->definitions as $definition) {
            $registry->register($definition);
        }

        return $registry;
    }
}
