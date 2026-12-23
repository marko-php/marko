<?php

declare(strict_types=1);

use Marko\Core\Container\PreferenceRegistry;
use Marko\Core\Discovery\ClassFileParser;
use Marko\Core\Discovery\DiscoverySkip;
use Marko\Core\Discovery\DiscoverySkips;
use Marko\Core\Exceptions\ModuleException;
use Marko\Core\Module\ModuleManifest;
use Marko\Routing\Exceptions\RouteException;
use Marko\Routing\RouteCacheContributor;
use Marko\Routing\RouteCollection;
use Marko\Routing\RouteCollector;

/** @var list<string> $methodAttributeTempDirectories */
$methodAttributeTempDirectories = [];

/** @var list<Closure> $methodAttributeAutoloaders */
$methodAttributeAutoloaders = [];

afterEach(function (): void {
    global $methodAttributeTempDirectories, $methodAttributeAutoloaders;

    foreach ($methodAttributeAutoloaders as $autoloader) {
        spl_autoload_unregister($autoloader);
    }

    foreach ($methodAttributeTempDirectories as $directory) {
        methodAttributeRemoveDirectory($directory);
    }

    $methodAttributeTempDirectories = [];
    $methodAttributeAutoloaders = [];
    DiscoverySkips::clear();
});

function methodAttributeRemoveDirectory(
    string $directory,
): void {
    if (!is_dir($directory)) {
        return;
    }

    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($items as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }

    rmdir($directory);
}

/**
 * A namespace no other test uses, so that a class is never declared twice in one process.
 */
function methodAttributeNamespace(): string
{
    return 'MethodAttr' . bin2hex(random_bytes(6));
}

/**
 * A module in a temporary directory whose classes are loaded by a require_once autoloader, as in an app.
 *
 * @param array<string, string> $files Path below src/ => source of the file
 * @param array<string, mixed> $composer Content of the composer.json of the module, when it has one
 */
function methodAttributeModule(
    string $namespace,
    array $files,
    array $composer = [],
    ?string $autoloadPrefix = null,
): ModuleManifest {
    global $methodAttributeTempDirectories, $methodAttributeAutoloaders;

    $directory = sys_get_temp_dir() . '/marko-method-attribute-' . bin2hex(random_bytes(8));
    $methodAttributeTempDirectories[] = $directory;

    foreach ($files as $path => $source) {
        if (!is_dir(dirname("$directory/src/$path"))) {
            mkdir(dirname("$directory/src/$path"), 0777, true);
        }

        file_put_contents("$directory/src/$path", "<?php\n\ndeclare(strict_types=1);\n\n$source");
    }

    if ($composer !== []) {
        file_put_contents("$directory/composer.json", json_encode($composer, JSON_THROW_ON_ERROR));
    }

    $prefix = "$namespace\\";
    $autoloader = static function (string $class) use ($prefix, $directory): void {
        $file = "$directory/src/" . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

        if (
            str_starts_with($class, $prefix)
            && is_file($file)
        ) {
            require_once $file;
        }
    };
    spl_autoload_register($autoloader);
    $methodAttributeAutoloaders[] = $autoloader;

    return new ModuleManifest(
        name: 'test/method-attribute',
        version: '1.0.0',
        path: $directory,
        autoload: [($autoloadPrefix ?? $prefix) => 'src/'],
    );
}

/**
 * The source of a controller class with one method that has the given attributes.
 *
 * @param list<string> $uses Names to import
 */
function methodAttributeController(
    string $namespace,
    array $uses,
    string $attributes,
): string {
    $imports = implode('', array_map(fn (string $use): string => "use $use;\n", $uses));

    return <<<PHP
        namespace $namespace;

        $imports
        class ReportsController
        {
            $attributes
            public function reports(): void {}
        }
        PHP;
}

/**
 * @param array<ModuleManifest> $modules
 */
function methodAttributeCollect(
    array $modules,
): RouteCollection {
    return new RouteCollector(new PreferenceRegistry(), new ClassFileParser())->collect($modules);
}

/**
 * @param array<ModuleManifest> $modules
 */
function methodAttributeFailure(
    array $modules,
): ?RouteException {
    try {
        methodAttributeCollect($modules);
    } catch (RouteException $exception) {
        return $exception;
    }

    return null;
}

it('throws for a controller whose only route attribute is a missing attribute of a module', function (
    bool $otherModule,
): void {
    $namespace = methodAttributeNamespace();
    $attributeNamespace = $otherModule ? methodAttributeNamespace() : $namespace;
    $attribute = "$attributeNamespace\\Attributes\\ReportRoute";
    $modules = [
        methodAttributeModule($namespace, [
            'Controllers/ReportsController.php' => methodAttributeController(
                "$namespace\\Controllers",
                [$attribute],
                "#[ReportRoute('/reports')]",
            ),
        ]),
    ];

    if ($otherModule) {
        $modules[] = methodAttributeModule($attributeNamespace, []);
    }

    $exception = methodAttributeFailure($modules);

    expect($exception)->toBeInstanceOf(RouteException::class)
        ->and($exception?->getMessage())
        ->toBe(
            "Attribute class '$attribute' not found on method '$namespace\\Controllers\\ReportsController::reports()'",
        );
})->with([
    'the same module' => [false],
    'another module' => [true],
]);

/**
 * The source of a route attribute: a Route subclass.
 */
function methodAttributeRouteAttribute(
    string $namespace,
): string {
    return <<<PHP
        namespace $namespace;

        use Attribute;
        use Marko\Routing\Attributes\Route;

        #[Attribute(Attribute::TARGET_METHOD)]
        readonly class ReportRoute extends Route
        {
            public function getMethod(): string
            {
                return 'GET';
            }
        }
        PHP;
}

it('throws for a controller whose only route attribute of the app misses its use line', function (
    bool $attributeModuleFirst,
): void {
    $namespace = methodAttributeNamespace();
    $attributeNamespace = methodAttributeNamespace();
    $controllerModule = methodAttributeModule($namespace, [
        'Controllers/ReportsController.php' => methodAttributeController(
            "$namespace\\Controllers",
            [],
            "#[ReportRoute('/reports')]",
        ),
    ]);
    $attributeModule = methodAttributeModule($attributeNamespace, [
        'Attributes/ReportRoute.php' => methodAttributeRouteAttribute("$attributeNamespace\\Attributes"),
    ]);

    $exception = methodAttributeFailure(
        $attributeModuleFirst ? [$attributeModule, $controllerModule] : [$controllerModule, $attributeModule],
    );

    expect($exception)->toBeInstanceOf(RouteException::class)
        ->and($exception?->getMessage())
        ->toBe(
            "Attribute class '$namespace\\Controllers\\ReportRoute' not found on method '$namespace\\Controllers\\ReportsController::reports()'",
        )
        ->and($exception?->getSuggestion())
        ->toContain("use $attributeNamespace\\Attributes\\ReportRoute;");
})->with([
    'the module of the attribute comes first' => [true],
    'the module of the controller comes first' => [false],
]);

/**
 * Modules with a missing method attribute that is not an error.
 *
 * @return array<ModuleManifest>
 */
function methodAttributeIgnoredModules(
    string $scenario,
): array {
    $namespace = methodAttributeNamespace();
    $controller = fn (array $uses, string $attribute): string => methodAttributeController(
        "$namespace\\Controllers",
        $uses,
        $attribute,
    );
    $files = fn (string $source): array => ['Controllers/ReportsController.php' => $source];
    $emptyPrefix = new ModuleManifest(
        name: 'test/empty-prefix',
        version: '1.0.0',
        path: sys_get_temp_dir() . '/marko-method-attribute-none',
        autoload: ['' => 'src/'],
    );

    return match ($scenario) {
        'a name outside every module' => [
            methodAttributeModule($namespace, $files($controller(['JetBrains\PhpStorm\Pure'], '#[Pure]'))),
        ],
        'a name outside every module, next to a module with an empty prefix' => [
            methodAttributeModule($namespace, $files($controller(['JetBrains\PhpStorm\Pure'], '#[Pure]'))),
            $emptyPrefix,
        ],
        'Override without a backslash' => [
            methodAttributeModule($namespace, $files($controller([], '#[Override]'))),
        ],
        'a name that matches no route attribute' => [
            methodAttributeModule($namespace, $files($controller([], '#[Cached]'))),
        ],
        'Pure without a backslash in a trait' => [
            methodAttributeModule($namespace, [
                'Traits/ReportsTrait.php' => <<<PHP
                    namespace $namespace\\Traits;

                    trait ReportsTrait
                    {
                        #[Pure]
                        public function reports(): void {}
                    }
                    PHP,
                'Controllers/ReportsController.php' => <<<PHP
                    namespace $namespace\\Controllers;

                    use $namespace\\Traits\\ReportsTrait;

                    class ReportsController
                    {
                        use ReportsTrait;
                    }
                    PHP,
            ]),
        ],
        'Pure without a backslash in a parent class of another namespace' => [
            methodAttributeModule($namespace, [
                'Base/BaseController.php' => <<<PHP
                    namespace $namespace\\Base;

                    class BaseController
                    {
                        #[Pure]
                        public function reports(): void {}
                    }
                    PHP,
                'Controllers/ReportsController.php' => <<<PHP
                    namespace $namespace\\Controllers;

                    use $namespace\\Base\\BaseController;

                    class ReportsController extends BaseController {}
                    PHP,
            ]),
        ],
        'a namespace that only starts like the one of a module' => [
            methodAttributeModule(
                $namespace,
                $files($controller(["{$namespace}Extra\\Attributes\\Absent"], '#[Absent]')),
                autoloadPrefix: $namespace,
            ),
        ],
    };
}

it('ignores missing method attributes on other classes', function (string $scenario): void {
    $routes = methodAttributeCollect(methodAttributeIgnoredModules($scenario));

    expect($routes->all())->toBeEmpty();
})->with([
    'a name outside every module',
    'a name outside every module, next to a module with an empty prefix',
    'Override without a backslash',
    'a name that matches no route attribute',
    'Pure without a backslash in a trait',
    'Pure without a backslash in a parent class of another namespace',
    'a namespace that only starts like the one of a module',
]);

/**
 * A module with a route attribute whose parent does not exist, and a module with a controller that uses it.
 *
 * @return array{attributes: ModuleManifest, controllers: ModuleManifest, attribute: string, controller: string}
 */
function methodAttributeBrokenModules(
    string $missingParent = 'Marko\NonExistentPackage\BaseRoute',
    array $attributeComposer = [],
): array {
    $namespace = methodAttributeNamespace();
    $attributeNamespace = methodAttributeNamespace();
    $attribute = "$attributeNamespace\\Attributes\\ReportRoute";

    return [
        'attributes' => methodAttributeModule($attributeNamespace, [
            'Attributes/ReportRoute.php' => <<<PHP
                namespace $attributeNamespace\\Attributes;

                use Attribute;
                use $missingParent;

                #[Attribute(Attribute::TARGET_METHOD)]
                class ReportRoute extends BaseRoute {}
                PHP,
        ], $attributeComposer),
        'controllers' => methodAttributeModule($namespace, [
            'Controllers/ReportsController.php' => methodAttributeController(
                "$namespace\\Controllers",
                [$attribute],
                "#[ReportRoute('/reports')]",
            ),
        ]),
        'attribute' => $attribute,
        'controller' => "$namespace\\Controllers\\ReportsController",
    ];
}

it('reports the missing parent of a route attribute of the app', function (bool $attributeFirst): void {
    $broken = methodAttributeBrokenModules();
    $modules = $attributeFirst
        ? [$broken['attributes'], $broken['controllers']]
        : [$broken['controllers'], $broken['attributes']];
    $message = "Attribute class '{$broken['attribute']}' on method '{$broken['controller']}::reports()'"
        . " cannot be loaded: it needs 'Marko\\NonExistentPackage\\BaseRoute', which does not exist";

    try {
        methodAttributeCollect($modules);
        $exception = null;
    } catch (Throwable $caught) {
        $exception = $caught;
    }

    // When the file of the attribute is read first, its own error stops the pass
    $expectedClass = $attributeFirst ? ModuleException::class : RouteException::class;

    expect($exception)->toBeInstanceOf($expectedClass)
        ->and($exception?->getMessage())->toContain("'Marko\\NonExistentPackage\\BaseRoute'")
        ->and($exception?->getPrevious())->toBeInstanceOf(Error::class);

    if (!$attributeFirst) {
        expect($exception?->getMessage())->toBe($message);
    }
})->with([
    'the controller is read first' => [false],
    'the attribute is read first' => [true],
]);

it('finds the routes of a controller whose attribute of the app exists', function (): void {
    $namespace = methodAttributeNamespace();
    $attributeNamespace = methodAttributeNamespace();
    $modules = [
        methodAttributeModule($attributeNamespace, [
            'Attributes/ReportRoute.php' => methodAttributeRouteAttribute("$attributeNamespace\\Attributes"),
            'Attributes/Cached.php' => <<<PHP
                namespace $attributeNamespace\\Attributes;

                use Attribute;

                #[Attribute(Attribute::TARGET_METHOD)]
                class Cached {}
                PHP,
        ]),
        methodAttributeModule($namespace, [
            'Controllers/ReportsController.php' => methodAttributeController(
                "$namespace\\Controllers",
                ["$attributeNamespace\\Attributes\\ReportRoute"],
                "#[ReportRoute('/reports')]",
            ),
            'Services/ReportsController.php' => methodAttributeController(
                "$namespace\\Services",
                ["$attributeNamespace\\Attributes\\Cached"],
                '#[Cached]',
            ),
        ]),
    ];

    $routes = methodAttributeCollect($modules)->all();

    expect($routes)->toHaveCount(1)
        ->and($routes[0]->path)->toBe('/reports');
});

it('throws while the route cache is compiled', function (): void {
    $namespace = methodAttributeNamespace();
    $modules = [
        methodAttributeModule($namespace, [
            'Controllers/ReportsController.php' => methodAttributeController(
                "$namespace\\Controllers",
                ["$namespace\\Attributes\\ReportRoute"],
                "#[ReportRoute('/reports')]",
            ),
        ]),
    ];
    $contributor = new RouteCacheContributor(new RouteCollector(new PreferenceRegistry(), new ClassFileParser()));
    $compile = fn (): array => $contributor->compile($modules);

    expect($compile)->toThrow(
        RouteException::class,
        "Attribute class '$namespace\\Attributes\\ReportRoute' not found",
    );
});

it('ignores a method attribute whose file is skipped for a suggested package', function (bool $attributeFirst): void {
    DiscoverySkips::clear();
    $broken = methodAttributeBrokenModules('Marko\Nope\BaseRoute', ['suggest' => ['marko/nope' => 'Adds routes']]);
    $modules = $attributeFirst
        ? [$broken['attributes'], $broken['controllers']]
        : [$broken['controllers'], $broken['attributes']];

    $routes = methodAttributeCollect($modules);

    expect($routes->all())->toBeEmpty()
        ->and(array_map(fn (DiscoverySkip $skip): string => $skip->className, DiscoverySkips::all()))
        ->toBe([$broken['attribute']]);
})->with([
    'the controller is read first' => [false],
    'the attribute is read first' => [true],
]);

it('ignores a method attribute whose file is skipped for a suggested third-party package', function (): void {
    DiscoverySkips::clear();
    $broken = methodAttributeBrokenModules(
        'Acme\GiftWrap\BaseRoute',
        ['suggest' => ['acme/gift-wrap' => 'Adds routes']],
    );

    $routes = methodAttributeCollect([$broken['controllers'], $broken['attributes']]);

    expect($routes->all())->toBeEmpty()
        ->and(array_map(fn (DiscoverySkip $skip): string => $skip->className, DiscoverySkips::all()))
        ->toBe([$broken['attribute']]);
});
