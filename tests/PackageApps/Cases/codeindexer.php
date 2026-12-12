<?php

declare(strict_types=1);

use Marko\CodeIndexer\Cache\IndexCache;
use Marko\CodeIndexer\ValueObject\ModuleInfo;
use Marko\CodeIndexer\ValueObject\ObserverEntry;
use Marko\CodeIndexer\ValueObject\RouteEntry;
use Marko\Core\Application;
use Marko\Tests\PackageApps\PackageCase;
use PackageApps\Codeindexer\OrderPlaced;

return new PackageCase(
    files: [
        ...packageAppModule('PackageApps\\Codeindexer\\'),
        'app/package-app/src/PingController.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Codeindexer;

            use Marko\Routing\Attributes\Get;
            use Marko\Routing\Http\Response;

            class PingController
            {
                #[Get('/ping')]
                public function ping(): Response
                {
                    return new Response('pong');
                }
            }
            PHP,
        'app/package-app/src/OrderPlaced.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Codeindexer;

            use Marko\Core\Event\Event;

            class OrderPlaced extends Event {}
            PHP,
        'app/package-app/src/LogOrderObserver.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Codeindexer;

            use Marko\Core\Attributes\Observer;

            #[Observer(event: OrderPlaced::class)]
            class LogOrderObserver
            {
                /** @noinspection PhpUnused */
                public function handle(
                    OrderPlaced $event,
                ): void {}
            }
            PHP,
    ],
    use: function (Application $app): void {
        $result = runIntegrationCommand($app, 'indexer:rebuild', ['--no-interaction']);
        $index = $app->container->get(IndexCache::class);

        $routes = array_filter(
            $index->getRoutes(),
            fn (RouteEntry $route): bool => $route->path === '/ping',
        );
        $observers = $index->findObserversForEvent(OrderPlaced::class);
        $modules = array_map(fn (ModuleInfo $module): string => $module->name, $index->getModules());

        expect($result['exitCode'])->toBe(0)
            ->and($result['output'])->toContain('Index rebuilt successfully.')
            ->and(file_exists(getcwd() . '/.marko/index.cache'))->toBeTrue()
            ->and($modules)->toContain('app/package-app')
            ->and(
                array_values(
                    array_map(
                        fn (RouteEntry $route): array => [$route->method, $route->class, $route->action],
                        $routes,
                    ),
                ),
            )
            ->toBe([['GET', 'PackageApps\\Codeindexer\\PingController', 'ping']])
            ->and(array_map(fn (ObserverEntry $observer): string => $observer->class, $observers))
            ->toBe(['PackageApps\\Codeindexer\\LogOrderObserver']);
    },
);
