<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\Core\Commands\DiscoveryCacheCommand;
use Marko\Core\Container\Container;
use Marko\Core\Discovery\DiscoveryCache;
use Marko\Core\Discovery\DiscoveryCompiler;
use Marko\Core\Discovery\DiscoverySkips;
use Marko\Core\Exceptions\DiscoveryCacheException;
use Marko\Core\Exceptions\PluginException;
use Marko\Core\Module\ManifestParser;
use Marko\Core\Module\ModuleDiscovery;
use Marko\Core\Module\ModuleRepositoryInterface;
use Marko\Core\Plugin\PluginArrangement;

require_once __DIR__ . '/PluginOrderProject.php';

describe('Plugin order from the discovery cache', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
            $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
            unset($_ENV[$key]);
            putenv($key);
        }

        $_ENV['APP_ENV'] = 'production';
        $this->base = null;
    });

    afterEach(function (): void {
        foreach ($this->savedEnv as $key => [$env, $process]) {
            unset($_ENV[$key]);
            putenv($key);

            if ($env !== null) {
                $_ENV[$key] = $env;
            }

            if ($process !== false) {
                putenv("$key=$process");
            }
        }

        if ($this->base !== null) {
            pluginOrderCleanup($this->base);
        }
    });

    it('shows the path of module.php for a wrong shape on a boot from the cache', function (): void {
        $project = pluginOrderStore();
        $this->base = $project['base'];
        pluginOrderCompile(pluginOrderBoot($project['base']));
        pluginOrderModulePhp($project, 'vendor/acme/checkout', "['disabledPlugins' => 'OldLoyaltyPlugin']");

        expect(fn (): Application => pluginOrderCachedBoot($project['base']))->toThrow(
            function (PluginException $exception) use ($project): void {
                expect($exception->getContext())
                    ->toEndWith(" in {$project['base']}/vendor/acme/checkout/module.php");
            },
        );
    });

    it('runs plugins in the same order from the cache as on a live boot', function (): void {
        $project = pluginOrderStore([
            'app/store' => pluginOrderList(['FraudCheckPlugin', 'OtherPlugins', 'ReserveStockPlugin']),
        ]);
        $this->base = $project['base'];
        $live = pluginOrderBoot($project['base']);
        pluginOrderCompile($live);

        $cached = pluginOrderCachedBoot($project['base']);

        expect($cached->container->get($project['ns'] . '\\OrderService')->place())
            ->toBe('placed fraud gift loyalty stock')
            ->and($cached->container->get(PluginArrangement::class)->toArray())
            ->toBe($live->container->get(PluginArrangement::class)->toArray())
            ->and($cached->container->get(PluginArrangement::class)->chains)->not->toBeEmpty();
    });

    it('gives the same order from the discovery cache', function (): void {
        $project = pluginOrderCatalog([
            'app/store' => pluginOrderList(
                ['StampPlugin', 'OtherPlugins', 'AuditSavePlugin'],
                'ProductRepository',
                'save',
            ),
        ]);
        $this->base = $project['base'];
        $live = pluginOrderBoot($project['base']);
        pluginOrderCompile($live);

        $cached = pluginOrderCachedBoot($project['base']);

        expect($cached->container->get($project['ns'] . '\\ProductRepository')->save())
            ->toBe('saved stamp log clean audit')
            ->and($cached->container->get(PluginArrangement::class)->classLists)
            ->toBe($live->container->get(PluginArrangement::class)->classLists);
    });

    it('takes the order of a cached boot from the cache file without arranging again', function (): void {
        $project = pluginOrderStore();
        $this->base = $project['base'];
        $target = $project['ns'] . '\\OrderService';
        pluginOrderCompile(pluginOrderBoot($project['base']), function (array $payload) use ($target): array {
            $chains = $payload['pluginArrangement']->chains;
            $chains[$target]['place']['before'] = array_reverse($chains[$target]['place']['before']);
            $payload['pluginArrangement'] = new PluginArrangement($payload['plugins'], $chains);

            return $payload;
        });

        $cached = pluginOrderCachedBoot($project['base']);

        expect($cached->container->get($target)->place())->toBe('placed fraud loyalty gift stock');
    });

    it('keeps disabled plugins off on a cached boot', function (): void {
        $project = pluginOrderStore([
            'app/store' => "['disabledPlugins' => [\\{ns}\\ReserveStockPlugin::class, \\{ns}\\TaxStampPlugin::class]]",
        ]);
        $this->base = $project['base'];
        pluginOrderCompile(pluginOrderBoot($project['base']));

        $app = pluginOrderCachedBoot($project['base']);
        $invoice = $app->container->get($project['ns'] . '\\InvoiceService');

        expect($app->container->get($project['ns'] . '\\OrderService')->place())->toBe('placed gift loyalty fraud')
            ->and($invoice->place())->toBe('placed')
            // Nothing is on for it, so it is the class itself and not an interceptor
            ->and($invoice::class)->toBe($project['ns'] . '\\InvoiceService');
    });

    it('reports a stale cache when a plugin key in module.php changed', function (string $moduleSource): void {
        $project = pluginOrderStore();
        $this->base = $project['base'];
        pluginOrderCompile(pluginOrderBoot($project['base']));
        pluginOrderModulePhp($project, 'app/store', $moduleSource);

        expect(fn (): Application => pluginOrderCachedBoot($project['base']))->toThrow(
            DiscoveryCacheException::class,
            "module.php of 'app/store' changed its enabled flag, sequence, globalMiddleware, plugins, " .
                'disabledPlugins or enabledPlugins since it was compiled',
        );
    })->with([
        'plugins' => [pluginOrderList(['FraudCheckPlugin', 'OtherPlugins'])],
        'disabledPlugins' => ["['disabledPlugins' => [\\{ns}\\ReserveStockPlugin::class]]"],
        'enabledPlugins' => ["['enabledPlugins' => [\\{ns}\\ReserveStockPlugin::class]]"],
    ]);

    it('refuses to compile a list that a boot would refuse', function (
        array $modules,
        string $message,
        array $files = [],
    ): void {
        $project = pluginOrderStore();
        $this->base = $project['base'];
        // Boots while the project is still good, which registers the autoloaders of app/ and modules/
        pluginOrderBoot($project['base']);

        foreach ($modules as $dir => $source) {
            pluginOrderModulePhp($project, $dir, $source);
        }

        foreach ($files as $file => $source) {
            file_put_contents("{$project['base']}/$file", str_replace('{ns}', $project['ns'], $source));
        }

        $discovery = new ModuleDiscovery(new ManifestParser());
        $manifests = [
            ...$discovery->discoverInVendor($project['base'] . '/vendor'),
            ...$discovery->discoverInModules($project['base'] . '/modules'),
            ...$discovery->discoverInApp($project['base'] . '/app'),
        ];

        expect(fn (): array => new DiscoveryCompiler(new Container())->compile($manifests))
            ->toThrow(PluginException::class, $message);
    })->with([
        'a list without the marker' => [
            ['app/store' => pluginOrderList(['FraudCheckPlugin'])],
            'OtherPlugins',
        ],
        'two lists in one tier' => [
            [
                'vendor/acme/checkout' => pluginOrderList(['ReserveStockPlugin', 'OtherPlugins']),
                'vendor/acme/gifting' => pluginOrderList(['GiftNotePlugin', 'OtherPlugins']),
            ],
            'acme/gifting',
        ],
        'a replacement that is not a subtype of the plugin target' => [
            [],
            'OtherOrderService',
            [
                'app/store/src/OtherOrderService.php' => "<?php\n\nnamespace {ns};\n\n"
                    . "#[\\Marko\\Core\\Attributes\\Preference(replaces: OrderService::class)]\n"
                    . "class OtherOrderService {}\n",
            ],
        ],
    ]);

    it('lists skipped plugin entries in the discovery:cache output', function (
        string $moduleSource,
        string $missingClass,
    ): void {
        DiscoverySkips::clear();
        $project = pluginOrderProject([
            'vendor/acme/checkout' => [
                'classes' => [
                    'OrderService' => pluginOrderService(),
                    'ReserveStockPlugin' => pluginOrderPlugin('ReserveStockPlugin', 'stock'),
                ],
            ],
            'app/store' => ['module' => $moduleSource, 'suggest' => 'initech/loyalty'],
        ]);
        $this->base = $project['base'];
        $app = pluginOrderBoot($project['base']);
        $command = new DiscoveryCacheCommand(
            new DiscoveryCompiler($app->container),
            $app->container->get(DiscoveryCache::class),
            $app->container->get(ModuleRepositoryInterface::class),
        );
        $stream = fopen('php://memory', 'r+');
        // Only what compiling skips may be listed, not what the boot above did
        DiscoverySkips::clear();

        try {
            $command->execute(new Input([]), new Output($stream));
            rewind($stream);

            expect((string) stream_get_contents($stream))->toContain(
                $project['base'] . "/app/store/module.php ($missingClass): missing $missingClass (initech/loyalty)",
            );
        } finally {
            DiscoverySkips::clear();
            fclose($stream);
        }
    })->with([
        'the block of a target class' => [
            "['plugins' => ['Initech\\Loyalty\\PointsService' => ['add' => ['disabled' => []]]]]",
            'Initech\\Loyalty\\PointsService',
        ],
        'an entry of a list' => [
            "['plugins' => [\\{ns}\\OrderService::class => ['place' => ['before' => "
                . "['Initech\\Loyalty\\PointsPlugin', \\Marko\\Core\\Plugin\\OtherPlugins::class]]]]]",
            'Initech\\Loyalty\\PointsPlugin',
        ],
        'a disabled plugin' => [
            "['disabledPlugins' => ['Initech\\Loyalty\\PointsPlugin']]",
            'Initech\\Loyalty\\PointsPlugin',
        ],
    ]);

    it('boots when every plugin on a class with an unrelated replacement is off', function (): void {
        $project = pluginOrderProject([
            'vendor/acme/checkout' => [
                'module' => pluginOrderList(['OtherPlugins', 'ReserveStockPlugin']),
                'classes' => [
                    'OrderService' => pluginOrderService(),
                    'ReserveStockPlugin' => pluginOrderPlugin('ReserveStockPlugin', 'stock'),
                ],
            ],
            'app/store' => [
                'module' => "['disabledPlugins' => [\\{ns}\\ReserveStockPlugin::class]]",
                'classes' => [
                    'OtherService' => "use Marko\\Core\\Attributes\\Preference;\n\n"
                        . "#[Preference(replaces: OrderService::class)]\nclass OtherService {}",
                ],
            ],
        ]);
        $this->base = $project['base'];
        $live = pluginOrderBoot($project['base']);
        pluginOrderCompile($live);

        $cached = pluginOrderCachedBoot($project['base']);

        expect($cached->container->get($project['ns'] . '\\OrderService')::class)
            ->toBe($project['ns'] . '\\OtherService')
            ->and($live->container->get($project['ns'] . '\\OrderService')::class)
            ->toBe($project['ns'] . '\\OtherService');

        // With the plugin on, the replacement is the problem, not the vendor's list
        pluginOrderModulePhp($project, 'app/store', '[]');

        expect(fn (): Application => pluginOrderBoot($project['base']))
            ->toThrow(PluginException::class, 'does not extend or implement');
    });

    it('still drops a plugin of a disabled module', function (string $dir, string $parent): void {
        $plugin = pluginOrderPlugin('OffPlugin', 'off');
        $project = pluginOrderProject([
            'vendor/acme/checkout' => ['classes' => ['OrderService' => pluginOrderService()]],
            // Names the plugin twice: the second time the class file is already included
            'app/store' => ['module' => "['disabledPlugins' => [\\{ns}\\OffPlugin::class], 'plugins' => ["
                . "\\{ns}\\OrderService::class => ['place' => ['before' => ["
                . '\\{ns}\\OffPlugin::class, \\Marko\\Core\\Plugin\\OtherPlugins::class]]], '
                . "\\{ns}\\OffService::class => ['place' => ['before' => ["
                . '\\Marko\\Core\\Plugin\\OtherPlugins::class]]]]]'],
            $dir => [
                'module' => "['enabled' => false]",
                'classes' => [
                    'OffPlugin' => str_replace('class OffPlugin', "class OffPlugin$parent", $plugin),
                    'OffService' => str_replace(
                        'class OffService',
                        "class OffService$parent",
                        pluginOrderService('OffService'),
                    ),
                ],
            ],
        ]);
        $this->base = $project['base'];

        // Discovery does not look inside a module of app/, so nothing autoloads a module nested in one
        if ($dir !== 'app/off') {
            require_once "{$project['base']}/$dir/src/OffPlugin.php";
            require_once "{$project['base']}/$dir/src/OffService.php";
        }

        $live = pluginOrderBoot($project['base']);
        pluginOrderCompile($live);
        $cached = pluginOrderCachedBoot($project['base']);

        expect($live->container->get($project['ns'] . '\\OrderService')->place())->toBe('placed')
            ->and($cached->container->get($project['ns'] . '\\OrderService')->place())->toBe('placed');
    })->with([
        'a module in app/' => ['app/off', ''],
        'a module inside the directory of an enabled module' => ['app/store/addons/off', ''],
        'a missing Marko parent class' => ['app/off', ' extends \\Marko\\Nothing\\Base'],
        'a missing third-party parent class' => ['app/off', ' extends \\Initech\\Absent\\Base'],
    ]);
});
