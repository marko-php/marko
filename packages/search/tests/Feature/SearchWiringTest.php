<?php

declare(strict_types=1);

namespace Marko\Search\Tests\Feature;

use Marko\Core\Application;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Search\Contracts\SearchableInterface;
use Marko\Search\Contracts\SearchDriverFactoryInterface;
use Marko\Search\Contracts\SearchInterface;
use Marko\Search\Driver\DatabaseSearchDriverFactory;
use Marko\Search\Exceptions\NoDriverException;
use Marko\Search\Value\SearchCriteria;

const SEARCH_WIRING_PACKAGES = [
    'core',
    'clock',
    'config',
    'database',
    'database-sqlite',
    'search',
];

readonly class WiringPostSearchable implements SearchableInterface
{
    public function getSearchableFields(): array
    {
        return ['title' => 2.0, 'body' => 1.0];
    }
}

/**
 * The application, project and app namespace of the running test, so afterEach can clean up.
 *
 * @return array{app: ?Application, project: ?string, namespace: ?string}
 */
function &searchWiringState(): array
{
    static $state = ['app' => null, 'project' => null, 'namespace' => null];

    return $state;
}

/**
 * The full name of a class of the app module of the running test.
 */
function searchWiringClass(
    string $name,
): string {
    return searchWiringState()['namespace'] . '\\' . $name;
}

/**
 * Write the classes (one class per file) of a module at the given path. A `__NS__` in a class body stands
 * for the namespace. When the module is a vendor package, nothing autoloads the temporary vendor/, so the
 * class files are loaded here.
 *
 * @param array<string, string> $classes Class name => class body
 */
function writeSearchWiringClasses(
    string $modulePath,
    string $namespace,
    array $classes,
    bool $load = false,
): void {
    makeIntegrationDirectory("$modulePath/src");

    foreach ($classes as $name => $body) {
        $file = "$modulePath/src/$name.php";
        file_put_contents(
            $file,
            str_replace(
                '__NS__',
                $namespace,
                "<?php\n\ndeclare(strict_types=1);\n\nnamespace __NS__;\n\n$body\n",
            ),
        );

        if ($load) {
            require_once $file;
        }
    }
}

/**
 * Boot a temporary project with the real module.php files and an app module holding the given classes
 * (one class per file) and an optional module.php. Every project gets its own namespace, because classes
 * stay loaded in the process. A `__NS__` in a class body or in the module file stands for that namespace.
 * The database holds a `posts` table with three rows, one of them matching "Hello".
 *
 * A vendor package (`acme/other-search`, namespace `{namespace}Vendor`) is written too when it has a
 * module file or classes; `__NS__` in its files stands for its own namespace.
 *
 * @param array<string, string> $classes Class name => class body
 * @param array<string, string> $vendorClasses Class name => class body of the vendor package
 */
function bootSearchWiring(
    array $classes = [],
    string $moduleFile = '',
    array $vendorClasses = [],
    string $vendorModuleFile = '',
): Application {
    $project = createIntegrationProject(SEARCH_WIRING_PACKAGES);
    $namespace = 'SearchWiring' . bin2hex(random_bytes(6));
    $state = &searchWiringState();
    $state['project'] = $project;
    $state['namespace'] = $namespace;

    makeIntegrationDirectory("$project/config");
    file_put_contents(
        "$project/config/database.php",
        '<?php return ' . var_export(['driver' => 'sqlite', 'database' => ':memory:'], true) . ';',
    );

    makeIntegrationDirectory("$project/app/shop/src");
    file_put_contents(
        "$project/app/shop/composer.json",
        json_encode([
            'name' => 'app/shop',
            'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
            'extra' => ['marko' => ['module' => true]],
        ], JSON_THROW_ON_ERROR),
    );

    if ($moduleFile !== '') {
        file_put_contents("$project/app/shop/module.php", str_replace('__NS__', $namespace, $moduleFile));
    }

    writeSearchWiringClasses("$project/app/shop", $namespace, $classes);

    if ($vendorModuleFile !== '') {
        $vendorNamespace = $namespace . 'Vendor';
        $vendorPath = "$project/vendor/acme/other-search";
        makeIntegrationDirectory($vendorPath);
        file_put_contents(
            "$vendorPath/composer.json",
            json_encode([
                'name' => 'acme/other-search',
                'autoload' => ['psr-4' => ["$vendorNamespace\\" => 'src/']],
                'extra' => ['marko' => ['module' => true]],
            ], JSON_THROW_ON_ERROR),
        );
        file_put_contents("$vendorPath/module.php", str_replace('__NS__', $vendorNamespace, $vendorModuleFile));
        writeSearchWiringClasses($vendorPath, $vendorNamespace, $vendorClasses, load: true);
    }

    $app = Application::boot($project);
    $state['app'] = $app;

    $connection = $app->container->get(ConnectionInterface::class);
    $connection->execute('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT, body TEXT)');
    $connection->execute("INSERT INTO posts (title, body) VALUES ('Hello world', 'first')");
    $connection->execute("INSERT INTO posts (title, body) VALUES ('Other', 'second')");
    $connection->execute("INSERT INTO posts (title, body) VALUES ('Third', 'nothing')");

    return $app;
}

afterEach(function (): void {
    $state = &searchWiringState();
    $state['app']?->shutdown();

    if ($state['project'] !== null) {
        removeIntegrationProject($state['project']);
    }

    $state = ['app' => null, 'project' => null, 'namespace' => null];
});

it('points to the factory when SearchInterface is requested without a binding', function (): void {
    $app = bootSearchWiring([
        'PostFinder' => <<<'PHP'
            use Marko\Search\Contracts\SearchInterface;

            readonly class PostFinder
            {
                public function __construct(
                    public SearchInterface $search,
                ) {}
            }
            PHP,
    ]);
    $caught = null;

    try {
        $app->container->get(searchWiringClass('PostFinder'));
    } catch (NoDriverException $caught) {
        // Any other exception propagates and fails the test with its own message.
    }

    expect($caught)
        ->toBeInstanceOf(NoDriverException::class)
        ->and($caught->getMessage())->toContain(SearchInterface::class)
        ->and($caught->getSuggestion())->toContain(SearchDriverFactoryInterface::class);
});

it('uses the database driver factory when no module binds one', function (): void {
    $app = bootSearchWiring();

    expect($app->container->get(SearchDriverFactoryInterface::class))
        ->toBeInstanceOf(DatabaseSearchDriverFactory::class);
});

it('searches a table through a driver made by the factory', function (): void {
    $app = bootSearchWiring();

    $result = $app->container->get(SearchDriverFactoryInterface::class)
        ->create('posts', new WiringPostSearchable())
        ->search('Hello', SearchCriteria::create('Hello'));

    expect($result->items)->toBe([['title' => 'Hello world', 'body' => 'first']])
        ->and($result->total)->toBe(1);
});

it('lets an application bind SearchInterface with the factory', function (): void {
    $app = bootSearchWiring(
        [
            'PostFinder' => <<<'PHP'
                use Marko\Search\Contracts\SearchInterface;
                use Marko\Search\Value\SearchCriteria;
                use Marko\Search\Value\SearchResult;

                readonly class PostFinder
                {
                    public function __construct(
                        private SearchInterface $search,
                    ) {}

                    public function find(
                        string $query,
                    ): SearchResult {
                        return $this->search->search($query, SearchCriteria::create($query));
                    }
                }
                PHP,
        ],
        <<<'PHP'
            <?php

            declare(strict_types=1);

            use Marko\Core\Container\ContainerInterface;
            use Marko\Search\Contracts\SearchDriverFactoryInterface;
            use Marko\Search\Contracts\SearchInterface;
            use Marko\Search\Tests\Feature\WiringPostSearchable;

            return [
                'bindings' => [
                    SearchInterface::class => function (ContainerInterface $container): SearchInterface {
                        return $container->get(SearchDriverFactoryInterface::class)
                            ->create('posts', new WiringPostSearchable());
                    },
                ],
            ];
            PHP,
    );

    $result = $app->container->get(searchWiringClass('PostFinder'))->find('Hello');

    expect($result->items)->toBe([['title' => 'Hello world', 'body' => 'first']])
        ->and($result->total)->toBe(1);
});

/**
 * The classes of a package for another engine: a driver and the factory that makes it.
 *
 * @return array<string, string>
 */
function otherEngineClasses(): array
{
    return [
        'OtherEngineDriver' => <<<'PHP'
            use Marko\Search\Contracts\SearchInterface;
            use Marko\Search\Value\SearchCriteria;
            use Marko\Search\Value\SearchResult;

            readonly class OtherEngineDriver implements SearchInterface
            {
                public function search(
                    string $query,
                    SearchCriteria $criteria,
                ): SearchResult {
                    return new SearchResult([['engine' => 'other']], 1, $query, 1, 15);
                }
            }
            PHP,
        'OtherEngineFactory' => <<<'PHP'
            use Marko\Search\Contracts\SearchableInterface;
            use Marko\Search\Contracts\SearchDriverFactoryInterface;
            use Marko\Search\Contracts\SearchInterface;

            readonly class OtherEngineFactory implements SearchDriverFactoryInterface
            {
                public function create(
                    string $tableName,
                    SearchableInterface $searchable,
                ): SearchInterface {
                    return new OtherEngineDriver();
                }
            }
            PHP,
    ];
}

it('lets a vendor package bind its own search driver factory', function (): void {
    $app = bootSearchWiring(
        vendorClasses: otherEngineClasses(),
        vendorModuleFile: <<<'PHP'
            <?php

            declare(strict_types=1);

            use Marko\Search\Contracts\SearchDriverFactoryInterface;

            return [
                'bindings' => [
                    SearchDriverFactoryInterface::class => \__NS__\OtherEngineFactory::class,
                ],
            ];
            PHP,
    );

    $factory = $app->container->get(SearchDriverFactoryInterface::class);
    $driver = $factory->create('posts', new WiringPostSearchable());

    expect($factory)
        ->toBeInstanceOf(searchWiringState()['namespace'] . 'Vendor\OtherEngineFactory')
        ->not->toBeInstanceOf(DatabaseSearchDriverFactory::class)
        ->and($driver->search('Hello', SearchCriteria::create('Hello'))->items)->toBe([['engine' => 'other']]);
});

it('lets an app module bind its own search driver factory', function (): void {
    $app = bootSearchWiring(
        otherEngineClasses(),
        <<<'PHP'
            <?php

            declare(strict_types=1);

            use Marko\Search\Contracts\SearchDriverFactoryInterface;

            return [
                'bindings' => [
                    SearchDriverFactoryInterface::class => \__NS__\OtherEngineFactory::class,
                ],
            ];
            PHP,
    );

    $factory = $app->container->get(SearchDriverFactoryInterface::class);
    $driver = $factory->create('posts', new WiringPostSearchable());

    expect($factory)
        ->toBeInstanceOf(searchWiringClass('OtherEngineFactory'))
        ->not->toBeInstanceOf(DatabaseSearchDriverFactory::class)
        ->and($driver->search('Hello', SearchCriteria::create('Hello'))->items)->toBe([['engine' => 'other']]);
});

it('uses a Preference of the database driver in the factory', function (): void {
    $app = bootSearchWiring([
        'ShopSearchDriver' => <<<'PHP'
            use Marko\Core\Attributes\Preference;
            use Marko\Search\Driver\DatabaseSearchDriver;

            #[Preference(replaces: DatabaseSearchDriver::class)]
            readonly class ShopSearchDriver extends DatabaseSearchDriver {}
            PHP,
    ]);

    $driver = $app->container->get(SearchDriverFactoryInterface::class)
        ->create('posts', new WiringPostSearchable());

    expect($driver)->toBeInstanceOf(searchWiringClass('ShopSearchDriver'))
        ->and($driver->search('Hello', SearchCriteria::create('Hello'))->total)->toBe(1);
});
