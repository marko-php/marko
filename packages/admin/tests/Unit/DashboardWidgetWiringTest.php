<?php

declare(strict_types=1);

namespace Marko\Admin\Tests\Unit\DashboardWidgetWiring;

use Marko\Admin\Contracts\DashboardWidgetInterface;
use Marko\Admin\Contracts\DashboardWidgetRegistryInterface;
use Marko\Admin\DashboardWidgetRegistry;
use Marko\Admin\Discovery\AdminSectionCacheContributor;
use Marko\Admin\Discovery\DashboardWidgetCacheContributor;
use Marko\Admin\Discovery\DashboardWidgetDefinition;
use Marko\Admin\Discovery\DiscoveredDashboardWidgets;
use Marko\Admin\Exceptions\AdminException;
use Marko\Core\Container\BindingRegistry;
use Marko\Core\Container\Container;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Discovery\CachedDiscovery;
use Marko\Core\Module\ModuleManifest;
use Marko\Core\Module\ModuleRepository;
use Marko\Core\Module\ModuleRepositoryInterface;
use RuntimeException;

readonly class WidgetRegistryReader
{
    public function __construct(
        public DashboardWidgetRegistryInterface $dashboardWidgetRegistry,
    ) {}
}

readonly class WidgetRegistryWriter
{
    public function __construct(
        public DashboardWidgetRegistryInterface $dashboardWidgetRegistry,
    ) {}
}

class ThrowingWidget implements DashboardWidgetInterface
{
    public function __construct()
    {
        // A constructor that reads a table db:migrate has not created yet.
        throw new RuntimeException("Table 'orders' doesn't exist");
    }

    public function render(): string
    {
        return '';
    }
}

/**
 * A warm discovery cache holding one widget record.
 */
function widgetWiringCache(
    string $className,
    string $id,
): CachedDiscovery {
    return new CachedDiscovery([
        AdminSectionCacheContributor::KEY => [],
        DashboardWidgetCacheContributor::KEY => [
            [
                'className' => $className,
                'id' => $id,
                'label' => 'Label',
                'permission' => '',
                'sortOrder' => 0,
            ],
        ],
    ]);
}

/**
 * @return array<string, mixed>
 */
function widgetWiringModule(): array
{
    return require dirname(__DIR__, 2) . '/module.php';
}

/**
 * Build a container wired with admin's module.php, plus what Application binds
 * before boot callbacks run: the module repository and the discovery cache.
 */
function widgetWiringContainer(
    CachedDiscovery $cachedDiscovery,
    ModuleManifest ...$modules,
): Container {
    $module = widgetWiringModule();

    $container = new Container();
    $container->instance(ContainerInterface::class, $container);
    $container->instance(CachedDiscovery::class, $cachedDiscovery);
    $container->instance(ModuleRepositoryInterface::class, new ModuleRepository($modules));

    new BindingRegistry($container)->registerModule(new ModuleManifest(
        name: 'marko/admin',
        version: '1.0.0',
        bindings: $module['bindings'],
        singletons: $module['singletons'] ?? [],
    ));

    return $container;
}

/**
 * Write PHP files into a fresh app module's src/ and return its manifest.
 *
 * @param array<string, string> $files file name => code
 */
function widgetWiringAppModule(
    array $files,
): ModuleManifest {
    $path = sys_get_temp_dir() . '/marko-admin-widget-wiring-' . bin2hex(random_bytes(8));
    mkdir($path . '/src', 0755, true);

    foreach ($files as $fileName => $code) {
        file_put_contents("$path/src/$fileName", $code);
    }

    return new ModuleManifest(
        name: 'app/widgets-' . basename($path),
        version: '1.0.0',
        path: $path,
    );
}

function removeWidgetWiringAppModule(
    ModuleManifest $module,
): void {
    array_map('unlink', glob($module->path . '/src/*.php') ?: []);
    rmdir($module->path . '/src');
    rmdir($module->path);
}

/**
 * A widget class in the given namespace.
 */
function widgetWiringCode(
    string $namespace,
    string $class,
    string $id,
    int $sortOrder = 0,
): string {
    return <<<PHP
<?php

declare(strict_types=1);

namespace $namespace;

use Marko\\Admin\\Attributes\\DashboardWidget;
use Marko\\Admin\\Contracts\\DashboardWidgetInterface;

#[DashboardWidget(id: '$id', label: '$class', sortOrder: $sortOrder)]
class $class implements DashboardWidgetInterface
{
    public function render(): string { return '<p>$id</p>'; }
}
PHP;
}

it('discovers dashboard widgets in every enabled module', function (): void {
    $first = widgetWiringAppModule([
        'RevenueWidget.php' => widgetWiringCode('DashboardWidgetWiringDiscover\\One', 'RevenueWidget', 'revenue'),
    ]);
    $second = widgetWiringAppModule([
        'OrdersWidget.php' => widgetWiringCode('DashboardWidgetWiringDiscover\\Two', 'OrdersWidget', 'orders'),
    ]);
    $container = widgetWiringContainer(new CachedDiscovery(), $first, $second);

    try {
        $container->call(widgetWiringModule()['boot']);
    } finally {
        removeWidgetWiringAppModule($first);
        removeWidgetWiringAppModule($second);
    }

    $definitions = $container->get(DashboardWidgetRegistryInterface::class)->definitions();
    $ids = array_map(
        static fn (DashboardWidgetDefinition $definition): string => $definition->id,
        $definitions,
    );

    expect($ids)->toBe(['revenue', 'orders'])
        ->and($definitions[0]->className)->toBe('DashboardWidgetWiringDiscover\\One\\RevenueWidget');
});

/**
 * Write a widget class to a file the test's own autoloader loads on demand, so the
 * class is autoloadable but not loaded until something asks for it.
 *
 * @return array{className: string, unregister: callable(): void}
 */
function widgetWiringAutoloadedWidget(
    string $namespace,
    string $class,
    string $id,
): array {
    $file = sys_get_temp_dir() . '/marko-admin-widget-autoload-' . bin2hex(random_bytes(8)) . '.php';
    file_put_contents($file, widgetWiringCode($namespace, $class, $id));
    $className = "$namespace\\$class";

    $autoloader = static function (string $requested) use ($className, $file): void {
        if ($requested === $className) {
            require $file;
        }
    };
    spl_autoload_register($autoloader);

    return [
        'className' => $className,
        'unregister' => static function () use ($autoloader, $file): void {
            spl_autoload_unregister($autoloader);
            unlink($file);
        },
    ];
}

it('restores dashboard widgets from the discovery cache without loading their classes', function (): void {
    $widget = widgetWiringAutoloadedWidget('DashboardWidgetWiringCached', 'CachedWidget', 'cached');
    // The only module points at a path that does not exist: a scan would find nothing.
    $missing = new ModuleManifest(
        name: 'app/missing',
        version: '1.0.0',
        path: sys_get_temp_dir() . '/marko-admin-widget-wiring-missing',
    );
    $container = widgetWiringContainer(new CachedDiscovery([
        AdminSectionCacheContributor::KEY => [],
        DashboardWidgetCacheContributor::KEY => [
            [
                'className' => $widget['className'],
                'id' => 'cached',
                'label' => 'Cached',
                'permission' => 'reports.view',
                'sortOrder' => 5,
            ],
        ],
    ]), $missing);

    try {
        $container->call(widgetWiringModule()['boot']);
        $definitions = $container->get(DashboardWidgetRegistryInterface::class)->definitions();
        $loaded = class_exists($widget['className'], false);
    } finally {
        $widget['unregister']();
    }

    expect($loaded)->toBeFalse()
        ->and($definitions)->toEqual([
            new DashboardWidgetDefinition($widget['className'], 'cached', 'Cached', 'reports.view', 5),
        ]);
});

it('throws when two widgets share an id', function (): void {
    $registry = widgetWiringContainer(new CachedDiscovery())->get(DashboardWidgetRegistryInterface::class);
    $registry->registerDefinition(new DashboardWidgetDefinition('App\\FirstWidget', 'revenue', 'First', '', 0));

    expect(fn () => $registry->registerDefinition(
        new DashboardWidgetDefinition('App\\SecondWidget', 'revenue', 'Second', '', 0),
    ))->toThrow(
        AdminException::class,
        "Dashboard widget with id 'revenue' is declared by both 'App\\FirstWidget' and 'App\\SecondWidget'",
    );
});

it('builds a widget only when it is asked for', function (): void {
    $widget = widgetWiringAutoloadedWidget('DashboardWidgetWiringBuild', 'BuiltWidget', 'built');
    $container = widgetWiringContainer(new CachedDiscovery([
        AdminSectionCacheContributor::KEY => [],
        DashboardWidgetCacheContributor::KEY => [
            [
                'className' => $widget['className'],
                'id' => 'built',
                'label' => 'Built',
                'permission' => '',
                'sortOrder' => 0,
            ],
        ],
    ]));

    try {
        $container->call(widgetWiringModule()['boot']);
        $registry = $container->get(DashboardWidgetRegistryInterface::class);
        $registry->definitions();
        $loadedBeforeGet = class_exists($widget['className'], false);

        $first = $registry->get('built');
        $second = $registry->get('built');
    } finally {
        $widget['unregister']();
    }

    expect($loadedBeforeGet)->toBeFalse()
        ->and($first)->toBeInstanceOf($widget['className'])
        ->and($first->render())->toBe('<p>built</p>')
        ->and($second)->not->toBe($first);
});

it('returns widget definitions by sort order, then discovery order', function (): void {
    $late = widgetWiringAppModule([
        'LateWidget.php' => widgetWiringCode('DashboardWidgetWiringSort\\One', 'LateWidget', 'late', sortOrder: 20),
    ]);
    $firstTie = widgetWiringAppModule([
        'FirstTieWidget.php' => widgetWiringCode(
            'DashboardWidgetWiringSort\\Two',
            'FirstTieWidget',
            'first-tie',
            sortOrder: 10,
        ),
    ]);
    $secondTie = widgetWiringAppModule([
        'SecondTieWidget.php' => widgetWiringCode(
            'DashboardWidgetWiringSort\\Three',
            'SecondTieWidget',
            'second-tie',
            sortOrder: 10,
        ),
    ]);
    $container = widgetWiringContainer(new CachedDiscovery(), $late, $firstTie, $secondTie);

    try {
        $container->call(widgetWiringModule()['boot']);
    } finally {
        removeWidgetWiringAppModule($late);
        removeWidgetWiringAppModule($firstTie);
        removeWidgetWiringAppModule($secondTie);
    }

    $ids = array_map(
        static fn (DashboardWidgetDefinition $definition): string => $definition->id,
        $container->get(DashboardWidgetRegistryInterface::class)->definitions(),
    );

    expect($ids)->toBe(['first-tie', 'second-tie', 'late']);
});

it('names the widget when its constructor throws', function (): void {
    $container = widgetWiringContainer(widgetWiringCache(ThrowingWidget::class, 'boom'));

    $container->call(widgetWiringModule()['boot']);
    $registry = $container->get(DashboardWidgetRegistryInterface::class);

    expect(fn () => $registry->get('boom'))->toThrow(
        AdminException::class,
        "Dashboard widget 'boom' (" . ThrowingWidget::class . ") could not be built: Table 'orders' doesn't exist",
    );

    try {
        $registry->get('boom');
    } catch (AdminException $e) {
        expect($e->getPrevious())->toBeInstanceOf(RuntimeException::class);
    }
});

it('tells you to recompile the discovery cache when a cached widget class no longer exists', function (): void {
    $container = widgetWiringContainer(widgetWiringCache('App\\Admin\\RemovedWidget', 'removed'));

    $container->call(widgetWiringModule()['boot']);
    $registry = $container->get(DashboardWidgetRegistryInterface::class);

    try {
        $registry->get('removed');
        $thrown = null;
    } catch (AdminException $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(AdminException::class)
        ->and($thrown?->getMessage())->toContain("Dashboard widget class 'App\\Admin\\RemovedWidget' does not exist")
        ->and($thrown?->getSuggestion())->toContain('marko discovery:cache');
});

it('throws when asked for an unknown widget id', function (): void {
    $registry = widgetWiringContainer(new CachedDiscovery())->get(DashboardWidgetRegistryInterface::class);

    expect(fn () => $registry->get('missing'))->toThrow(
        AdminException::class,
        "Dashboard widget 'missing' not found",
    );
});

it('shares one widget registry between consumers', function (): void {
    $container = widgetWiringContainer(new CachedDiscovery());

    $container->get(WidgetRegistryWriter::class)->dashboardWidgetRegistry->registerDefinition(
        new DashboardWidgetDefinition('App\\RevenueWidget', 'revenue', 'Revenue', '', 0),
    );

    $ids = array_map(
        static fn (DashboardWidgetDefinition $definition): string => $definition->id,
        $container->get(WidgetRegistryReader::class)->dashboardWidgetRegistry->definitions(),
    );

    expect($ids)->toBe(['revenue'])
        ->and(widgetWiringModule()['singletons'])->toContain(DiscoveredDashboardWidgets::class);
});

it('throws when a cached widget class does not implement the interface', function (): void {
    $container = widgetWiringContainer(widgetWiringCache(WidgetRegistryReader::class, 'reader'));

    $container->call(widgetWiringModule()['boot']);
    $registry = $container->get(DashboardWidgetRegistryInterface::class);

    expect(fn () => $registry->get('reader'))->toThrow(
        AdminException::class,
        "Class '" . WidgetRegistryReader::class . "' has #[DashboardWidget] attribute but does not implement DashboardWidgetInterface",
    );
});

it('throws when a preference swaps a widget for a class without the interface', function (): void {
    $widget = widgetWiringAutoloadedWidget('DashboardWidgetWiringPreference', 'SwappedWidget', 'swapped');
    $container = widgetWiringContainer(widgetWiringCache($widget['className'], 'swapped'));
    $container->instance($widget['className'], new WidgetRegistryReader(new DashboardWidgetRegistry($container)));

    try {
        $container->call(widgetWiringModule()['boot']);
        $registry = $container->get(DashboardWidgetRegistryInterface::class);

        expect(fn () => $registry->get('swapped'))->toThrow(
            AdminException::class,
            "Class '" . $widget['className'] . "' has #[DashboardWidget] attribute but does not implement DashboardWidgetInterface",
        );
    } finally {
        $widget['unregister']();
    }
});
