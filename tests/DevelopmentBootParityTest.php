<?php

declare(strict_types=1);

/**
 * A development boot that uses the vendor store has to discover exactly what a full live scan discovers. One
 * project is booted three times, each time in its own PHP process: a live scan (testing), the development boot
 * that builds the lists, and the development boot that reads them from the store.
 */

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

/**
 * The classes of the project by module, keyed by path inside src/.
 *
 * @return array<string, array{path: string, namespace: string, require: list<string>, classes: array<string, string>}>
 */
function devParityModules(
    string $namespace,
): array {
    $command = fn (string $className, string $name): string => <<<PHP
        #[\Marko\Core\Attributes\Command(name: '$name')]
        class $className implements \Marko\Core\Command\CommandInterface
        {
            public function execute(
                \Marko\Core\Command\Input \$input,
                \Marko\Core\Command\Output \$output,
            ): int {
                return 0;
            }
        }
        PHP;
    $observer = fn (string $className): string => <<<PHP
        #[\Marko\Core\Attributes\Observer(event: \\$namespace\Base\OrderPlaced::class)]
        class $className
        {
            public function handle(\\$namespace\Base\OrderPlaced \$event): void {}
        }
        PHP;
    $controller = fn (string $className, string $path): string => <<<PHP
        class $className
        {
            #[\Marko\Routing\Attributes\Get('$path')]
            public function index(): void {}
        }
        PHP;
    $entity = fn (string $className, string $table): string => <<<PHP
        #[\Marko\Database\Attributes\Table('$table')]
        class $className extends \Marko\Database\Entity\Entity {}
        PHP;
    $configSection = fn (string $className, string $section): string => <<<PHP
        #[\Marko\Config\Attributes\ConfigSection('$section')]
        class $className {}
        PHP;
    $responder = fn (string $className): string => <<<PHP
        #[\Marko\Routing\Attributes\HttpExceptionResponder]
        class $className implements \Marko\Routing\Http\HttpExceptionResponderInterface
        {
            public function respond(
                \Marko\Core\Exceptions\HttpExceptionInterface \$exception,
                \Marko\Routing\Http\Request \$request,
            ): ?\Marko\Routing\Http\Response {
                return null;
            }
        }
        PHP;

    return [
        'base' => [
            'path' => 'vendor/acme/base',
            'namespace' => "$namespace\\Base",
            'require' => [],
            'classes' => [
                'OrderPlaced' => 'class OrderPlaced extends \Marko\Core\Event\Event {}',
                'LogOrder' => $observer('LogOrder'),
                'SyncCommand' => $command('SyncCommand', 'base:sync'),
                'Greeter' => 'class Greeter {}',
                'PriceCalculator' => <<<'PHP'
                    class PriceCalculator
                    {
                        public function calculate(): void {}
                    }
                    PHP,
                'HomeController' => $controller('HomeController', '/dev-parity'),
                'ListsPosts' => <<<'PHP'
                    trait ListsPosts
                    {
                        #[\Marko\Routing\Attributes\Get('/dev-parity/posts')]
                        public function index(): void {}
                    }
                    PHP,
                'BaseSettings' => $configSection('BaseSettings', 'dev_parity_base'),
                'BaseResponder' => $responder('BaseResponder'),
                'Entity/Author' => $entity('Author', 'dev_parity_authors'),
                'BaseHelper' => 'class BaseHelper {}',
            ],
        ],
        'blog' => [
            'path' => 'vendor/acme/blog',
            'namespace' => "$namespace\\Blog",
            'require' => ['acme/base'],
            'classes' => [
                'NotifyAuthor' => $observer('NotifyAuthor'),
                'PublishCommand' => $command('PublishCommand', 'blog:publish'),
                'RoundPrice' => <<<PHP
                    #[\Marko\Core\Attributes\Plugin(target: \\$namespace\Base\PriceCalculator::class)]
                    class RoundPrice
                    {
                        #[\Marko\Core\Attributes\Before]
                        public function calculate(): void {}
                    }
                    PHP,
                'LoudGreeter' => <<<PHP
                    #[\Marko\Core\Attributes\Preference(replaces: \\$namespace\Base\Greeter::class)]
                    class LoudGreeter extends \\$namespace\Base\Greeter {}
                    PHP,
                // No attribute in this file: its routes come from the trait
                'PostController' => <<<PHP
                    class PostController
                    {
                        use \\$namespace\Base\ListsPosts;
                    }
                    PHP,
                'BlogSettings' => $configSection('BlogSettings', 'dev_parity_blog'),
                'BlogResponder' => $responder('BlogResponder'),
                'Entity/Post' => $entity('Post', 'dev_parity_posts'),
                'BlogHelper' => 'class BlogHelper {}',
            ],
        ],
        'app' => [
            'path' => 'app/demo',
            'namespace' => "$namespace\\App",
            'require' => ['acme/blog'],
            'classes' => [
                'AuditOrder' => $observer('AuditOrder'),
                'ReportCommand' => $command('ReportCommand', 'app:report'),
                'AboutController' => $controller('AboutController', '/dev-parity/about'),
                'AppSettings' => $configSection('AppSettings', 'dev_parity_app'),
                'AppResponder' => $responder('AppResponder'),
                'Entity/Visit' => $entity('Visit', 'dev_parity_visits'),
                'AppHelper' => 'class AppHelper {}',
            ],
        ],
    ];
}

/**
 * @return string The base path of the project
 */
function devParityCreateProject(): string
{
    $id = bin2hex(random_bytes(8));
    $base = sys_get_temp_dir() . "/marko-dev-parity-$id";

    mkdir("$base/vendor/composer", 0755, true);
    file_put_contents("$base/vendor/composer/installed.json", '{"packages":[]}');

    foreach (devParityModules("DevParity$id") as $name => $module) {
        $path = "$base/{$module['path']}";
        mkdir("$path/src/Entity", 0755, true);
        file_put_contents("$path/composer.json", json_encode([
            'name' => "acme/$name",
            'require' => (object) array_fill_keys($module['require'], '*'),
            'autoload' => ['psr-4' => ["{$module['namespace']}\\" => 'src/']],
            'extra' => ['marko' => ['module' => true]],
        ], JSON_THROW_ON_ERROR));

        foreach ($module['classes'] as $file => $declaration) {
            $namespace = str_starts_with($file, 'Entity/') ? "{$module['namespace']}\\Entity" : $module['namespace'];
            file_put_contents(
                "$path/src/$file.php",
                "<?php\n\ndeclare(strict_types=1);\n\nnamespace $namespace;\n\n$declaration\n",
            );
        }
    }

    return $base;
}

/**
 * Boot the project in its own PHP process, where no class of an earlier boot is declared, and return what it
 * discovered. Routes, commands, observers, plugins and preferences come from the booted application; the rest
 * is asked for after the boot, before shutdown() clears the record of the lists.
 *
 * @return array{results: array<string, list<mixed>>, walks: int, output: string}
 */
function devParityBoot(
    string $base,
    string $appEnvironment,
): array {
    $script = "$base/boot.php";
    file_put_contents($script, '<?php
declare(strict_types=1);
$loader = require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ';
$base = ' . var_export($base, true) . ';

foreach (glob("$base/vendor/acme/*/composer.json") as $composerFile) {
    foreach (json_decode(file_get_contents($composerFile), true)["autoload"]["psr-4"] as $prefix => $path) {
        $loader->addPsr4($prefix, dirname($composerFile) . "/" . rtrim($path, "/"));
    }
}

$app = Marko\Core\Application::boot($base);
// Before the discoveries below walk anything of their own
$walks = Marko\Core\Discovery\DiscoveryScope::walkCount();

$routes = array_values($app->container->get(Marko\Routing\RouteCollection::class)->all());
$orderPlaced = json_decode(file_get_contents("$base/vendor/acme/base/composer.json"), true)["autoload"]["psr-4"];
$orderPlaced = array_key_first($orderPlaced) . "OrderPlaced";
$preferences = new ReflectionProperty($app->preferenceRegistry, "preferences")->getValue($app->preferenceRegistry);
$entities = new Marko\Database\Entity\EntityDiscovery(new Marko\Core\Discovery\ClassFileParser())
    ->discoverAll($app->vendorPath, $app->modulesPath, $app->appPath);

echo json_encode(["walks" => $walks, "results" => [
    "routes" => array_map(
        fn ($route) => [$route->method, $route->path, $route->controller, $route->action],
        $routes,
    ),
    "commands" => array_map(get_object_vars(?), array_values($app->commandRegistry->all())),
    "observers" => array_map(get_object_vars(?), $app->observerRegistry->getObserversFor($orderPlaced)),
    "plugins" => array_map(
        get_object_vars(?),
        array_values($app->container->get(Marko\Core\Plugin\PluginArrangement::class)->definitions),
    ),
    "preferences" => array_map(null, array_keys($preferences), array_values($preferences)),
    "entities" => $entities,
    "configSections" => new Marko\Config\Discovery\ConfigSectionDiscovery()->discover($app->modules),
    "responders" => array_map(
        get_object_vars(?),
        new Marko\Routing\Discovery\HttpExceptionResponderDiscovery()->discoverAll($app->modules),
    ),
]]);
$app->shutdown();
');

    $environment = array_filter(
        getenv(),
        fn (string $name): bool => !in_array(
            $name,
            ['PARATEST', 'TEST_TOKEN', 'UNIQUE_TEST_TOKEN', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED'],
            true,
        )
            && !str_starts_with($name, 'PEST_PARALLEL'),
        ARRAY_FILTER_USE_KEY,
    );
    $environment['APP_ENV'] = $appEnvironment;

    $errorFile = "$base/stderr.log";
    $process = proc_open(
        [PHP_BINARY, '-d', 'display_errors=stderr', $script],
        [1 => ['pipe', 'w'], 2 => ['file', $errorFile, 'w']],
        $pipes,
        $base,
        $environment,
    );

    if (!is_resource($process)) {
        throw new RuntimeException('Unable to start the boot subprocess.');
    }

    $stdout = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $exitCode = proc_close($process);
    $output = "exit code $exitCode\nstdout: $stdout\nstderr: " . file_get_contents($errorFile);
    $printed = json_decode($stdout, true);

    expect($exitCode)->toBe(0, $output)
        ->and(is_array($printed))->toBeTrue($output);

    return [...$printed, 'output' => $output];
}

/**
 * The three boots of one project, run once for every test of this file.
 *
 * @return array{
 *     live: array{results: array<string, list<mixed>>, walks: int, output: string},
 *     building: array{results: array<string, list<mixed>>, walks: int, output: string},
 *     stored: array{results: array<string, list<mixed>>, walks: int, output: string},
 *     lists: array<string, list<string>>
 * } lists holds the store the building boot wrote: file names keyed by directory relative to the project
 */
function devParityBoots(): array
{
    static $boots = null;

    if ($boots !== null) {
        return $boots;
    }

    $base = devParityCreateProject();

    try {
        $live = devParityBoot($base, 'testing');
        $building = devParityBoot($base, 'development');
        $store = json_decode(
            (string) file_get_contents("$base/storage/cache/discovery-development-vendor.json"),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $stored = devParityBoot($base, 'development');
    } finally {
        devParityRemoveDirectory($base);
    }

    $lists = [];

    foreach ($store['directories'] as $directory => $files) {
        $lists[substr($directory, strlen("$base/"))] = array_map(basename(?), $files);
    }

    return $boots = ['live' => $live, 'building' => $building, 'stored' => $stored, 'lists' => $lists];
}

function devParityRemoveDirectory(
    string $directory,
): void {
    foreach (array_diff(scandir($directory), ['.', '..']) as $item) {
        $path = "$directory/$item";

        if (is_dir($path)) {
            devParityRemoveDirectory($path);
        } else {
            unlink($path);
        }
    }

    rmdir($directory);
}

// ---------------------------------------------------------------------------
// Tests
// ---------------------------------------------------------------------------

it(
    'discovers the same routes, commands, observers, plugins and preferences from the store as from a live scan',
    function (): void {
        ['live' => $live, 'building' => $building, 'stored' => $stored, 'lists' => $lists] = devParityBoots();
        $kinds = array_flip(['routes', 'commands', 'observers', 'plugins', 'preferences']);
        $expected = array_intersect_key($live['results'], $kinds);

        expect(array_map(count(?), $expected))->toBe(
            ['routes' => 3, 'commands' => 3, 'observers' => 3, 'plugins' => 1, 'preferences' => 1],
            $live['output'],
        )
            ->and(array_intersect_key($building['results'], $kinds))->toBe($expected, $building['output'])
            ->and(array_intersect_key($stored['results'], $kinds))->toBe($expected, $stored['output'])
            // The last boot used the store: it walked the app module only, and no vendor directory
            ->and($stored['walks'])->toBe(1, $stored['output'])
            ->and(in_array('PostController.php', $lists['vendor/acme/blog/src'], true))->toBeTrue($building['output'])
            ->and(in_array('BlogHelper.php', $lists['vendor/acme/blog/src'], true))->toBeFalse($building['output']);
    },
);

it(
    'discovers the same entities, config sections and exception responders from the store as from a live scan',
    function (): void {
        ['live' => $live, 'building' => $building, 'stored' => $stored, 'lists' => $lists] = devParityBoots();
        $kinds = array_flip(['entities', 'configSections', 'responders']);
        $expected = array_intersect_key($live['results'], $kinds);

        expect(array_map(count(?), $expected))->toBe(
            ['entities' => 3, 'configSections' => 3, 'responders' => 3],
            $live['output'],
        )
            ->and(array_intersect_key($building['results'], $kinds))->toBe($expected, $building['output'])
            ->and(array_intersect_key($stored['results'], $kinds))->toBe($expected, $stored['output'])
            // Sections and responders of the last boot come from the stored lists
            ->and(in_array('BaseSettings.php', $lists['vendor/acme/base/src'], true))->toBeTrue($building['output'])
            ->and(in_array('BaseResponder.php', $lists['vendor/acme/base/src'], true))->toBeTrue($building['output'])
            ->and(in_array('BaseHelper.php', $lists['vendor/acme/base/src'], true))->toBeFalse($building['output']);
    },
);
