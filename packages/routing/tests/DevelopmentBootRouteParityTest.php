<?php

declare(strict_types=1);

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

/**
 * A temp project with one installed vendor package, acme/blog: a controller that declares a route, a trait
 * with a route, a controller that takes its routes from the trait and has no attribute in its own file, and
 * a class without routes.
 */
function routeParityCreateProject(): string
{
    $id = bin2hex(random_bytes(8));
    $namespace = "RouteParity$id";
    $base = sys_get_temp_dir() . "/marko-route-parity-$id";
    $package = "$base/vendor/acme/blog";

    mkdir("$package/src", 0755, true);
    mkdir("$base/vendor/composer", 0755, true);
    file_put_contents("$base/vendor/composer/installed.json", '{"packages":[]}');
    file_put_contents("$package/composer.json", json_encode([
        'name' => 'acme/blog',
        'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
        'extra' => ['marko' => ['module' => true]],
    ], JSON_THROW_ON_ERROR));

    $classes = [
        'HomeController' => <<<'PHP'
            class HomeController
            {
                #[\Marko\Routing\Attributes\Get('/route-parity')]
                public function index(): void {}
            }
            PHP,
        'ListsPosts' => <<<'PHP'
            trait ListsPosts
            {
                #[\Marko\Routing\Attributes\Get('/route-parity/posts')]
                public function index(): void {}

                #[\Marko\Routing\Attributes\Post('/route-parity/posts')]
                public function store(): void {}
            }
            PHP,
        'PostController' => <<<'PHP'
            class PostController
            {
                use ListsPosts;
            }
            PHP,
        'PostFormatter' => 'class PostFormatter {}',
    ];

    foreach ($classes as $className => $declaration) {
        file_put_contents(
            "$package/src/$className.php",
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace $namespace;\n\n$declaration\n",
        );
    }

    return $base;
}

/**
 * Boot the project in its own PHP process, where no class of an earlier boot is declared, and return the
 * routes of the booted application in registration order.
 *
 * @return array{routes: list<list<string>>, output: string}
 */
function routeParityBoot(
    string $base,
    string $appEnvironment,
): array {
    $script = "$base/boot.php";
    file_put_contents($script, '<?php
declare(strict_types=1);
$loader = require ' . var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ';
$base = ' . var_export($base, true) . ';

foreach (glob("$base/vendor/acme/*/composer.json") as $composerFile) {
    foreach (json_decode(file_get_contents($composerFile), true)["autoload"]["psr-4"] as $prefix => $path) {
        $loader->addPsr4($prefix, dirname($composerFile) . "/" . rtrim($path, "/"));
    }
}

$app = Marko\Core\Application::boot($base);
$routes = array_values($app->container->get(Marko\Routing\RouteCollection::class)->all());

echo json_encode(array_map(
    fn ($route) => [$route->method, $route->path, $route->controller, $route->action],
    $routes,
));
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
    $routes = json_decode($stdout, true);

    expect($exitCode)->toBe(0, $output)
        ->and(is_array($routes))->toBeTrue($output);

    return ['routes' => $routes, 'output' => $output];
}

function routeParityRemoveDirectory(
    string $directory,
): void {
    foreach (array_diff(scandir($directory), ['.', '..']) as $item) {
        $path = "$directory/$item";

        if (is_dir($path)) {
            routeParityRemoveDirectory($path);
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
    'finds the inherited routes of a controller in an installed vendor package on a second development boot',
    function (): void {
        $base = routeParityCreateProject();

        try {
            $live = routeParityBoot($base, 'testing');
            $building = routeParityBoot($base, 'development');
            $stored = routeParityBoot($base, 'development');
            $store = json_decode(
                (string) file_get_contents("$base/storage/cache/discovery-development-vendor.json"),
                true,
                flags: JSON_THROW_ON_ERROR,
            );
            $listed = array_map(basename(?), $store['directories']["$base/vendor/acme/blog/src"]);
            $paths = array_column($live['routes'], 1);
            // The order of routes within a module is the order of the filesystem walk
            sort($paths);

            expect($paths)->toBe(['/route-parity', '/route-parity/posts', '/route-parity/posts'], $live['output'])
                ->and($building['routes'])->toBe($live['routes'], $building['output'])
                ->and($stored['routes'])->toBe($live['routes'], $stored['output'])
                ->and(in_array('PostController.php', $listed, true))->toBeTrue($building['output'])
                ->and(in_array('PostFormatter.php', $listed, true))->toBeFalse($building['output']);
        } finally {
            routeParityRemoveDirectory($base);
        }
    },
);
