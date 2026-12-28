<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Marko\Core\Application;
use Marko\Core\Discovery\DiscoveryScope;
use Marko\Core\Discovery\DiscoverySkips;
use Marko\Core\Discovery\ParsedFiles;
use Marko\Core\Discovery\VendorAttributeFiles;

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

/**
 * Set APP_ENV to development and clear the other keys that steer a boot, in both $_ENV and the real
 * environment. Returns a closure that restores the original values.
 */
function vendorBootEnv(): Closure
{
    $keys = ['MARKO_ENV', 'APP_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'];
    $saved = [];
    $savedReal = [];

    foreach ($keys as $key) {
        $saved[$key] = $_ENV[$key] ?? null;
        $savedReal[$key] = getenv($key);
        unset($_ENV[$key]);
        putenv($key);
    }

    $_ENV['APP_ENV'] = 'development';
    putenv('APP_ENV=development');

    return function () use ($keys, $saved, $savedReal): void {
        foreach ($keys as $key) {
            if ($saved[$key] === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $saved[$key];
            }

            putenv($savedReal[$key] === false ? $key : "$key=$savedReal[$key]");
        }
    };
}

function vendorBootCommandSource(
    string $commandName,
): string {
    $className = vendorBootCommandClass($commandName);

    return <<<PHP
        #[\Marko\Core\Attributes\Command(name: '$commandName')]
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
}

/**
 * "blog:publish" is the class BlogPublishCommand.
 */
function vendorBootCommandClass(
    string $commandName,
): string {
    return str_replace(' ', '', ucwords(str_replace(':', ' ', $commandName))) . 'Command';
}

/**
 * Write a class into the src directory of a module of a temp project, in the namespace the module declares.
 *
 * @return string The path of the class file
 */
function vendorBootWriteClass(
    string $modulePath,
    string $className,
    string $declaration,
): string {
    $composer = json_decode(
        (string) file_get_contents("$modulePath/composer.json"),
        true,
        flags: JSON_THROW_ON_ERROR,
    );
    $namespace = rtrim((string) array_key_first($composer['autoload']['psr-4']), '\\');
    $path = "$modulePath/src/$className.php";
    file_put_contents($path, "<?php\n\ndeclare(strict_types=1);\n\nnamespace $namespace;\n\n$declaration\n");

    return $path;
}

function vendorBootWriteCommand(
    string $modulePath,
    string $commandName,
): string {
    return vendorBootWriteClass(
        $modulePath,
        vendorBootCommandClass($commandName),
        vendorBootCommandSource($commandName),
    );
}

/**
 * Write the composer.json of a module with an empty src directory.
 *
 * @param array<string, string> $suggest
 */
function vendorBootWriteModule(
    string $modulePath,
    string $name,
    string $namespace,
    array $suggest = [],
): void {
    mkdir("$modulePath/src", 0755, true);
    file_put_contents("$modulePath/composer.json", json_encode([
        'name' => $name,
        'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
        'suggest' => $suggest,
        'extra' => ['marko' => ['module' => true]],
    ], JSON_THROW_ON_ERROR));
}

/**
 * A temp project with vendor/composer/installed.json, vendor/acme/blog as a real directory,
 * vendor/acme/linked as a symlink to packages/linked and an app module. Each of the three has one
 * command and one class without an attribute.
 *
 * @return array{base: string, namespace: string}
 */
function vendorBootCreateProject(
    bool $withInstalledJson = true,
): array {
    $id = bin2hex(random_bytes(8));
    $namespace = "VendorBoot$id";
    $base = sys_get_temp_dir() . "/marko-vendor-boot-$id";

    mkdir("$base/vendor/composer", 0755, true);

    if ($withInstalledJson) {
        file_put_contents("$base/vendor/composer/installed.json", '{"packages":[]}');
    }

    $modules = [
        'blog' => "$base/vendor/acme/blog",
        'linked' => "$base/packages/linked",
        'app' => "$base/app/demo",
    ];

    foreach ($modules as $name => $path) {
        $module = ucfirst($name);
        vendorBootWriteModule($path, "acme/$name", "$namespace\\$module");
        vendorBootWriteCommand($path, "$name:run");
        vendorBootWriteClass($path, "{$module}Plain", "class {$module}Plain {}");
    }

    symlink("$base/packages/linked", "$base/vendor/acme/linked");

    // ModuleAutoloader registers only modules/ and app/; a live scan loads every vendor file, a list does not
    $loader = vendorBootClassLoader();
    $loader->addPsr4("$namespace\\Blog\\", "$base/vendor/acme/blog/src");
    $loader->addPsr4("$namespace\\Linked\\", "$base/vendor/acme/linked/src");

    return ['base' => $base, 'namespace' => $namespace];
}

function vendorBootClassLoader(): ClassLoader
{
    return require dirname(__DIR__, 4) . '/vendor/autoload.php';
}

function vendorBootRemoveDirectory(
    string $directory,
): void {
    foreach (array_diff(scandir($directory), ['.', '..']) as $item) {
        $path = "$directory/$item";

        if (
            is_dir($path)
            && !is_link($path)
        ) {
            vendorBootRemoveDirectory($path);
        } else {
            unlink($path);
        }
    }

    rmdir($directory);
}

/**
 * Boot the project and shut the application down again; what it discovered stays readable.
 */
function vendorBootRun(
    string $base,
): Application {
    $app = new Application("$base/vendor", "$base/modules", "$base/app");
    $app->initialize();
    $app->shutdown();

    return $app;
}

/**
 * Boot the project in development in its own PHP process, where no class of an earlier boot is declared
 * and an edited file is included anew.
 *
 * @return array{commands: list<string>, declared: bool, skipped: list<string>, error: ?string, output: string}
 *        declared says whether $askedClass is declared after the boot, without loading it; error is the message
 *        of a boot that threw, with every other value empty
 */
function vendorBootSubprocess(
    string $base,
    string $askedClass = 'stdClass',
): array {
    $script = "$base/boot.php";
    file_put_contents($script, '<?php
declare(strict_types=1);
$loader = require ' . var_export(dirname(__DIR__, 4) . '/vendor/autoload.php', true) . ';
$base = ' . var_export($base, true) . ';

foreach (glob("$base/vendor/acme/*/composer.json") as $composerFile) {
    foreach (json_decode(file_get_contents($composerFile), true)["autoload"]["psr-4"] as $prefix => $path) {
        $loader->addPsr4($prefix, dirname($composerFile) . "/" . rtrim($path, "/"));
    }
}

try {
    $app = Marko\Core\Application::boot($base);
} catch (Throwable $e) {
    echo json_encode(["commands" => [], "declared" => false, "skipped" => [], "error" => $e->getMessage()]);
    exit(0);
}

echo json_encode([
    "commands" => array_column(array_values($app->commandRegistry->all()), "name"),
    "declared" => class_exists(' . var_export($askedClass, true) . ', false),
    "skipped" => array_column(Marko\Core\Discovery\DiscoverySkips::all(), "className"),
    "error" => null,
]);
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
    $environment['APP_ENV'] = 'development';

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
    $result = json_decode($stdout, true);

    expect($exitCode)->toBe(0, $output)
        ->and(is_array($result))->toBeTrue($output);

    return [...$result, 'output' => $output];
}

function vendorBootStorePath(
    string $base,
): string {
    return "$base/storage/cache/discovery-development-vendor.json";
}

/**
 * Switch the environment vendorBootEnv() set to production; its closure restores it.
 */
function vendorBootProduction(): void
{
    $_ENV['APP_ENV'] = 'production';
    putenv('APP_ENV=production');
}

/**
 * Write a store that matches installed.json and gives the src directory of acme/blog an empty list, which
 * leaves out its command.
 */
function vendorBootPlantStore(
    string $base,
): void {
    $installed = "$base/vendor/composer/installed.json";
    mkdir(dirname(vendorBootStorePath($base)), 0755, true);
    file_put_contents(vendorBootStorePath($base), json_encode([
        'version' => 2,
        'installed' => ['hash' => hash_file('xxh128', $installed), 'modifiedTime' => filemtime($installed)],
        'directories' => ['vendor/acme/blog/src' => []],
    ], JSON_THROW_ON_ERROR));
}

function vendorBootResetState(): void
{
    VendorAttributeFiles::clear();
    DiscoverySkips::clear();
    DiscoveryScope::close();
    ParsedFiles::clear();
}

beforeEach(function (): void {
    vendorBootResetState();
    $this->restoreEnv = vendorBootEnv();
});

afterEach(function (): void {
    vendorBootResetState();
    ($this->restoreEnv)();
});

// ---------------------------------------------------------------------------
// Tests
// ---------------------------------------------------------------------------

it(
    'does not walk an installed vendor package and reads only its listed files on a second development boot',
    function (): void {
        ['base' => $base] = vendorBootCreateProject();

        try {
            vendorBootRun($base);
            $app = vendorBootRun($base);

            $listed = ['BlogRunCommand.php'];
            $symlinked = ['LinkedRunCommand.php', 'LinkedPlain.php'];
            $application = ['AppRunCommand.php', 'AppPlain.php'];

            // Two walks: the app module and the symlinked package
            expect($app->commandRegistry->has('blog:run'))->toBeTrue()
                ->and(DiscoveryScope::walkCount())->toBe(2)
                ->and(DiscoveryScope::readCount())->toBe(count([...$listed, ...$symlinked, ...$application]));
        } finally {
            vendorBootRemoveDirectory($base);
        }
    },
);

it('does not load a vendor class that is not on the list on a second development boot', function (): void {
    ['base' => $base, 'namespace' => $namespace] = vendorBootCreateProject();

    try {
        // Nothing references this class
        $plain = "$namespace\\Blog\\BlogPlain";
        $first = vendorBootSubprocess($base, $plain);
        $second = vendorBootSubprocess($base, $plain);

        expect($first['declared'])->toBeTrue($first['output'])
            ->and($second['declared'])->toBeFalse($second['output'])
            ->and(in_array('blog:run', $second['commands'], true))->toBeTrue($second['output']);
    } finally {
        vendorBootRemoveDirectory($base);
    }
});

it('scans a symlinked vendor package live on every development boot', function (): void {
    ['base' => $base] = vendorBootCreateProject();

    try {
        vendorBootRun($base);
        vendorBootWriteCommand("$base/packages/linked", 'linked:second');
        $second = vendorBootRun($base);
        vendorBootWriteCommand("$base/packages/linked", 'linked:third');
        $third = vendorBootRun($base);
        $stored = json_decode(
            (string) file_get_contents(vendorBootStorePath($base)),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        expect($second->commandRegistry->has('linked:second'))->toBeTrue()
            ->and($third->commandRegistry->has('linked:third'))->toBeTrue()
            // The installed package has a list, the symlinked one and the app module have none
            ->and(array_keys($stored['directories']))->toBe(['vendor/acme/blog/src']);
    } finally {
        vendorBootRemoveDirectory($base);
    }
});

it('rebuilds the vendor lists when installed.json changes', function (Closure $change): void {
    ['base' => $base] = vendorBootCreateProject();

    try {
        vendorBootRun($base);

        // Leave the command out of the stored list, so only a rebuilt list can find it
        $store = vendorBootStorePath($base);
        $stored = json_decode((string) file_get_contents($store), true, flags: JSON_THROW_ON_ERROR);
        $stored['directories']['vendor/acme/blog/src'] = [];
        file_put_contents($store, json_encode($stored, JSON_THROW_ON_ERROR));

        $unchanged = vendorBootRun($base);
        $installed = "$base/vendor/composer/installed.json";
        clearstatcache(true, $installed);
        $change($installed, filemtime($installed));
        $changed = vendorBootRun($base);

        expect($unchanged->commandRegistry->has('blog:run'))->toBeFalse()
            ->and($changed->commandRegistry->has('blog:run'))->toBeTrue();
    } finally {
        vendorBootRemoveDirectory($base);
    }
})->with([
    'content' => [function (string $installed, int $modifiedTime): void {
        file_put_contents($installed, '{"packages":[1]}');
        touch($installed, $modifiedTime);
    }],
    'modified time only' => [function (string $installed, int $modifiedTime): void {
        touch($installed, $modifiedTime + 100);
    }],
]);

it('scans vendor live and writes no vendor store when installed.json does not exist', function (): void {
    ['base' => $base] = vendorBootCreateProject(false);

    try {
        vendorBootRun($base);
        $app = vendorBootRun($base);
        clearstatcache();

        expect($app->commandRegistry->has('blog:run'))->toBeTrue()
            // The app module, the symlinked package and the installed one
            ->and(DiscoveryScope::walkCount())->toBe(3)
            ->and(file_exists(vendorBootStorePath($base)))->toBeFalse();
    } finally {
        vendorBootRemoveDirectory($base);
    }
});

it(
    'discovers a class added to or edited in an app or modules module between two development boots',
    function (): void {
        ['base' => $base, 'namespace' => $namespace] = vendorBootCreateProject();
        $shop = "$base/modules/shop";
        vendorBootWriteModule($shop, 'acme/shop', "$namespace\\Shop");
        vendorBootWriteCommand($shop, 'shop:run');

        try {
            $first = vendorBootSubprocess($base);
            vendorBootWriteCommand($shop, 'shop:added');
            vendorBootWriteCommand("$base/app/demo", 'app:added');
            // The class without an attribute gets one
            vendorBootWriteClass(
                "$base/app/demo",
                'AppPlain',
                str_replace('class AppPlainCommand', 'class AppPlain', vendorBootCommandSource('app:plain')),
            );
            $second = vendorBootSubprocess($base);
            // The order within a module is the order of the filesystem walk
            sort($first['commands']);
            sort($second['commands']);

            expect($first['commands'])->toBe(['app:run', 'blog:run', 'linked:run', 'shop:run'], $first['output'])
                ->and($second['commands'])->toBe(
                    ['app:added', 'app:plain', 'app:run', 'blog:run', 'linked:run', 'shop:added', 'shop:run'],
                    $second['output'],
                );
        } finally {
            vendorBootRemoveDirectory($base);
        }
    },
);

it('records the skip of a vendor file without an attribute again on a second development boot', function (): void {
    ['base' => $base, 'namespace' => $namespace] = vendorBootCreateProject();
    $blog = "$base/vendor/acme/blog";
    // A second package: its class extends one of a package it only suggests, which is not installed
    $extra = "$base/vendor/acme/extra";
    vendorBootWriteModule($extra, 'acme/extra', "$namespace\\Extra", ['marko/nope' => 'Optional']);
    vendorBootWriteClass($extra, 'NopeExtender', 'class NopeExtender extends \Marko\Nope\Thing {}');

    try {
        $first = vendorBootSubprocess($base);
        $stored = json_decode(
            (string) file_get_contents(vendorBootStorePath($base)),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $second = vendorBootSubprocess($base);

        expect($stored['directories']['vendor/acme/extra/src'])
            ->toBe(['vendor/acme/extra/src/NopeExtender.php'], $first['output'])
            ->and($stored['directories']['vendor/acme/blog/src'])
            ->toBe(['vendor/acme/blog/src/BlogRunCommand.php'], $first['output'])
            ->and($first['skipped'])->toBe(["$namespace\\Extra\\NopeExtender"], $first['output'])
            ->and($second['skipped'])->toBe(["$namespace\\Extra\\NopeExtender"], $second['output']);
    } finally {
        vendorBootRemoveDirectory($base);
    }
});

it(
    'stops the boot and saves no vendor store when a vendor file without an attribute cannot be loaded',
    function (): void {
        ['base' => $base, 'namespace' => $namespace] = vendorBootCreateProject();
        // A second installed package, scanned after acme/blog, so a list is already built when the boot stops
        $broken = "$base/vendor/acme/zbroken";
        vendorBootWriteModule($broken, 'acme/zbroken', "$namespace\\Zbroken");
        vendorBootWriteClass($broken, 'Broken', 'class Broken extends \Nope\Missing\Thing {}');

        try {
            $first = vendorBootSubprocess($base);
            $storedAfterFirst = file_exists(vendorBootStorePath($base));
            $second = vendorBootSubprocess($base);
            clearstatcache();

            expect(str_contains((string) $first['error'], 'Nope\Missing\Thing'))->toBeTrue($first['output'])
                ->and($storedAfterFirst)->toBeFalse($first['output'])
                ->and($second['error'])->toBe($first['error'], $second['output'])
                ->and(file_exists(vendorBootStorePath($base)))->toBeFalse($second['output']);
        } finally {
            vendorBootRemoveDirectory($base);
        }
    },
);

it('does not read the vendor store on a production boot', function (): void {
    ['base' => $base] = vendorBootCreateProject();

    try {
        vendorBootProduction();
        vendorBootPlantStore($base);
        $app = vendorBootRun($base);

        expect($app->commandRegistry->has('blog:run'))->toBeTrue();
    } finally {
        vendorBootRemoveDirectory($base);
    }
});

it('does not write the vendor store on a production boot', function (): void {
    ['base' => $base] = vendorBootCreateProject();

    try {
        vendorBootProduction();
        $app = vendorBootRun($base);
        clearstatcache();

        expect($app->commandRegistry->has('blog:run'))->toBeTrue()
            ->and(file_exists(vendorBootStorePath($base)))->toBeFalse();
    } finally {
        vendorBootRemoveDirectory($base);
    }
});

it('does not use the vendor record of an earlier development boot in a production boot', function (): void {
    ['base' => $base] = vendorBootCreateProject();
    // Not shut down, so what this boot recorded is still there when the next one starts
    $development = new Application("$base/vendor", "$base/modules", "$base/app");

    try {
        vendorBootPlantStore($base);
        $development->initialize();
        vendorBootProduction();
        $production = vendorBootRun($base);

        expect($development->commandRegistry->has('blog:run'))->toBeFalse()
            ->and($production->commandRegistry->has('blog:run'))->toBeTrue();
    } finally {
        $development->shutdown();
        vendorBootRemoveDirectory($base);
    }
});

it('clears the vendor record on shutdown', function (): void {
    ['base' => $base] = vendorBootCreateProject();
    $app = new Application("$base/vendor", "$base/modules", "$base/app");

    try {
        $app->initialize();

        expect(VendorAttributeFiles::isEnabled())->toBeTrue()
            ->and(array_keys(VendorAttributeFiles::all()))->toBe(["$base/vendor/acme/blog/src"]);

        $app->shutdown();

        expect(VendorAttributeFiles::isEnabled())->toBeFalse()
            ->and(VendorAttributeFiles::all())->toBeEmpty();
    } finally {
        $app->shutdown();
        vendorBootRemoveDirectory($base);
    }
});

it('boots when a vendor file that is not on the saved list can no longer be loaded', function (): void {
    ['base' => $base, 'namespace' => $namespace] = vendorBootCreateProject();

    try {
        $first = vendorBootSubprocess($base);
        // installed.json is unchanged, so the saved list, which leaves this file out, still holds
        vendorBootWriteClass(
            "$base/vendor/acme/blog",
            'BlogPlain',
            'class BlogPlain extends \Nope\Missing\Thing {}',
        );
        $second = vendorBootSubprocess($base, "$namespace\\Blog\\BlogPlain");

        expect($first['error'])->toBeNull($first['output'])
            ->and($second['error'])->toBeNull($second['output'])
            ->and($second['declared'])->toBeFalse($second['output'])
            ->and(in_array('blog:run', $second['commands'], true))->toBeTrue($second['output']);
    } finally {
        vendorBootRemoveDirectory($base);
    }
});
