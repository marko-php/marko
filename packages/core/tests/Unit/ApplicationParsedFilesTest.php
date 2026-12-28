<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Core\Discovery\ClassFileParser;
use Marko\Core\Discovery\ParsedFiles;

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

/**
 * Set APP_ENV and clear the other keys that steer a boot, in both $_ENV and the real environment.
 * Returns a closure that restores the original values.
 */
function parsedBootEnv(
    string $environment = 'testing',
): Closure {
    $keys = ['MARKO_ENV', 'APP_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'];
    $saved = [];
    $savedReal = [];

    foreach ($keys as $key) {
        $saved[$key] = $_ENV[$key] ?? null;
        $savedReal[$key] = getenv($key);
        unset($_ENV[$key]);
        putenv($key);
    }

    $_ENV['APP_ENV'] = $environment;
    putenv("APP_ENV=$environment");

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

/**
 * Create a temp project with one app module holding one class file per given class name.
 *
 * @param list<string> $classNames
 * @return string The base path of the project
 */
function parsedBootCreateProject(
    string $namespace,
    array $classNames,
): string {
    $basePath = sys_get_temp_dir() . '/marko-parsed-boot-' . bin2hex(random_bytes(8));
    $modulePath = $basePath . '/app/demo';
    mkdir($modulePath . '/src', 0755, true);
    mkdir($basePath . '/vendor', 0755, true);
    file_put_contents($modulePath . '/composer.json', json_encode([
        'name' => 'app/demo',
        'extra' => ['marko' => ['module' => true]],
    ]));

    foreach ($classNames as $className) {
        file_put_contents($modulePath . "/src/$className.php", parsedBootClassSource($namespace, $className));
    }

    return $basePath;
}

function parsedBootClassSource(
    string $namespace,
    string $className,
): string {
    return "<?php\n\ndeclare(strict_types=1);\n\nnamespace $namespace;\n\nclass $className {}\n";
}

function parsedBootCommandSource(
    string $namespace,
    string $className,
    string $commandName,
): string {
    return <<<PHP
        <?php

        declare(strict_types=1);

        namespace $namespace;

        use Marko\Core\Attributes\Command;
        use Marko\Core\Command\CommandInterface;
        use Marko\Core\Command\Input;
        use Marko\Core\Command\Output;

        #[Command(name: '$commandName')]
        class $className implements CommandInterface
        {
            public function execute(
                Input \$input,
                Output \$output,
            ): int {
                return 0;
            }
        }
        PHP;
}

/**
 * Write a command class into the module of a temp project.
 *
 * @return string The path of the class file
 */
function parsedBootAddCommand(
    string $basePath,
    string $namespace,
    string $className,
    string $commandName,
): string {
    $path = "$basePath/app/demo/src/$className.php";
    file_put_contents($path, parsedBootCommandSource($namespace, $className, $commandName));

    return $path;
}

function parsedBootStorePath(
    string $basePath,
): string {
    return "$basePath/storage/cache/discovery-development.json";
}

/**
 * Write a store whose entry matches the file as it is now, with the given class name.
 */
function parsedBootPlantStore(
    string $basePath,
    string $path,
    string $className,
): void {
    clearstatcache(true, $path);
    $store = parsedBootStorePath($basePath);
    mkdir(dirname($store), 0755, true);
    $entry = ['modifiedTime' => filemtime($path), 'size' => filesize($path), 'classNames' => [$className]];
    $key = substr($path, strlen("$basePath/"));
    file_put_contents($store, json_encode(['version' => 2, 'files' => [$key => $entry]], JSON_THROW_ON_ERROR));
}

function parsedBootRemoveDirectory(
    string $directory,
): void {
    foreach (array_diff(scandir($directory), ['.', '..']) as $item) {
        $path = "$directory/$item";

        if (is_dir($path)) {
            parsedBootRemoveDirectory($path);
        } else {
            unlink($path);
        }
    }

    rmdir($directory);
}

/**
 * Boot the project and shut the application down again; what it discovered stays readable.
 */
function parsedBootApplication(
    string $basePath,
    bool $useDiscoveryCache = true,
): Application {
    $app = new Application("$basePath/vendor", "$basePath/modules", "$basePath/app");
    $app->initialize($useDiscoveryCache);
    $app->shutdown();

    return $app;
}

/**
 * Boot the project with error_log() pointed at a file.
 *
 * @return array{app: Application, log: string}
 */
function parsedBootApplicationWithLog(
    string $basePath,
): array {
    $errorLog = "$basePath/error.log";
    $previous = ini_set('error_log', $errorLog);

    try {
        $app = parsedBootApplication($basePath);
    } finally {
        ini_set('error_log', (string) $previous);
    }

    return ['app' => $app, 'log' => is_file($errorLog) ? (string) file_get_contents($errorLog) : ''];
}

/**
 * Boot the project in development in its own PHP process, where a file edited since an earlier boot
 * is included anew.
 *
 * @return array{commands: list<string>, output: string}
 */
function parsedBootSubprocess(
    string $basePath,
): array {
    $script = "$basePath/boot.php";
    file_put_contents($script, '<?php
declare(strict_types=1);
require ' . var_export(dirname(__DIR__, 4) . '/vendor/autoload.php', true) . ';
$app = Marko\Core\Application::boot(' . var_export($basePath, true) . ');
echo json_encode(array_column(array_values($app->commandRegistry->all()), "name"));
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

    $errorFile = "$basePath/stderr.log";
    $process = proc_open(
        [PHP_BINARY, '-d', 'display_errors=stderr', $script],
        [1 => ['pipe', 'w'], 2 => ['file', $errorFile, 'w']],
        $pipes,
        $basePath,
        $environment,
    );

    if (!is_resource($process)) {
        throw new RuntimeException('Unable to start the boot subprocess.');
    }

    $stdout = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $exitCode = proc_close($process);
    $output = "exit code $exitCode\nstdout: $stdout\nstderr: " . file_get_contents($errorFile);
    $commands = json_decode($stdout, true);

    expect($exitCode)->toBe(0, $output)
        ->and(is_array($commands))->toBeTrue($output);

    return ['commands' => $commands, 'output' => $output];
}

// ---------------------------------------------------------------------------
// Tests
// ---------------------------------------------------------------------------

it('parses no file on a second development boot with no changes', function (): void {
    $restore = parsedBootEnv('development');
    $namespace = 'ParsedBootUnchanged' . bin2hex(random_bytes(8));
    $project = parsedBootCreateProject($namespace, ['Alpha', 'Beta']);

    try {
        // A class with an attribute, which boot also checks
        parsedBootAddCommand($project, $namespace, 'Gamma', 'parsed:gamma');
        parsedBootApplication($project);
        $firstParseCount = ParsedFiles::parseCount();

        parsedBootApplication($project);

        expect($firstParseCount)->toBe(3)
            ->and(ParsedFiles::parseCount())->toBe(0);
    } finally {
        parsedBootRemoveDirectory($project);
        $restore();
    }
});

it('does not read the store on a production boot', function (): void {
    $restore = parsedBootEnv('production');
    $namespace = 'ParsedBootNoRead' . bin2hex(random_bytes(8));
    $project = parsedBootCreateProject($namespace, []);

    try {
        $path = parsedBootAddCommand($project, $namespace, 'Real', 'parsed:real');
        parsedBootPlantStore($project, $path, "$namespace\\Wrong");

        $app = parsedBootApplication($project);

        expect($app->commandRegistry->has('parsed:real'))->toBeTrue();
    } finally {
        parsedBootRemoveDirectory($project);
        $restore();
    }
});

it('does not write the store on a production boot', function (): void {
    $restore = parsedBootEnv('production');
    $project = parsedBootCreateProject('ParsedBootNoWrite' . bin2hex(random_bytes(8)), ['Alpha']);

    try {
        parsedBootApplication($project);
        clearstatcache();

        expect(ParsedFiles::parseCount())->toBe(1)
            ->and(file_exists("$project/storage"))->toBeFalse();
    } finally {
        parsedBootRemoveDirectory($project);
        $restore();
    }
});

it('boots in development with a corrupt store and reports it', function (): void {
    $restore = parsedBootEnv('development');
    $namespace = 'ParsedBootCorrupt' . bin2hex(random_bytes(8));
    $project = parsedBootCreateProject($namespace, []);

    try {
        parsedBootAddCommand($project, $namespace, 'Real', 'parsed:real');
        $store = parsedBootStorePath($project);
        mkdir(dirname($store), 0755, true);
        file_put_contents($store, '{"version":1,');

        ['app' => $app, 'log' => $log] = parsedBootApplicationWithLog($project);

        expect($app->commandRegistry->has('parsed:real'))->toBeTrue()
            ->and($log)->toContain("'$store' could not be read: Syntax error");
    } finally {
        parsedBootRemoveDirectory($project);
        $restore();
    }
});

it('boots in development when the store cannot be written and reports it', function (): void {
    $restore = parsedBootEnv('development');
    $namespace = 'ParsedBootUnwritable' . bin2hex(random_bytes(8));
    $project = parsedBootCreateProject($namespace, []);

    try {
        parsedBootAddCommand($project, $namespace, 'Real', 'parsed:real');
        // A file where the storage directory belongs cannot be written through, whoever runs the test
        file_put_contents("$project/storage", '');

        ['app' => $app, 'log' => $log] = parsedBootApplicationWithLog($project);
        $store = parsedBootStorePath($project);

        expect($app->commandRegistry->has('parsed:real'))->toBeTrue()
            ->and($log)->toContain("'$store' could not be written: ")
            ->toContain('Not a directory');
    } finally {
        parsedBootRemoveDirectory($project);
        $restore();
    }
});

it('uses the store in a development boot without the discovery cache', function (
    bool $useDiscoveryCache,
    ?string $cacheEnabled,
): void {
    $restore = parsedBootEnv('development');

    if ($cacheEnabled !== null) {
        $_ENV['DISCOVERY_CACHE_ENABLED'] = $cacheEnabled;
    }

    $project = parsedBootCreateProject('ParsedBootNoCache' . bin2hex(random_bytes(8)), ['Alpha']);

    try {
        parsedBootApplication($project, $useDiscoveryCache);
        $firstParseCount = ParsedFiles::parseCount();

        parsedBootApplication($project, $useDiscoveryCache);

        expect($firstParseCount)->toBe(1)
            ->and(ParsedFiles::parseCount())->toBe(0);
    } finally {
        parsedBootRemoveDirectory($project);
        $restore();
    }
})->with([
    'the cache not requested' => [false, null],
    'the cache disabled' => [true, 'false'],
]);

it('discovers a class in a file added between two development boots', function (): void {
    $restore = parsedBootEnv('development');
    $namespace = 'ParsedBootAdded' . bin2hex(random_bytes(8));
    $project = parsedBootCreateProject($namespace, ['Alpha']);

    try {
        parsedBootApplication($project);
        parsedBootAddCommand($project, $namespace, 'Added', 'parsed:added');

        $app = parsedBootApplication($project);

        // Only the added file is parsed
        expect($app->commandRegistry->has('parsed:added'))->toBeTrue()
            ->and(ParsedFiles::parseCount())->toBe(1);
    } finally {
        parsedBootRemoveDirectory($project);
        $restore();
    }
});

it('discovers the new name of a class renamed between two development boots', function (): void {
    $namespace = 'ParsedBootRenamed' . bin2hex(random_bytes(8));
    $project = parsedBootCreateProject($namespace, []);

    try {
        $path = parsedBootAddCommand($project, $namespace, 'Before', 'parsed:before');
        $first = parsedBootSubprocess($project);
        // The longer names change the size of the file, so the change shows within the same second
        file_put_contents($path, parsedBootCommandSource($namespace, 'Afterwards', 'parsed:afterwards'));

        $second = parsedBootSubprocess($project);

        expect(in_array('parsed:before', $first['commands'], true))->toBeTrue($first['output'])
            ->and(in_array('parsed:afterwards', $second['commands'], true))->toBeTrue($second['output'])
            ->and(in_array('parsed:before', $second['commands'], true))->toBeFalse($second['output']);
    } finally {
        parsedBootRemoveDirectory($project);
    }
});

it('no longer discovers a class whose file was deleted between two development boots', function (): void {
    $restore = parsedBootEnv('development');
    $namespace = 'ParsedBootDeleted' . bin2hex(random_bytes(8));
    $project = parsedBootCreateProject($namespace, ['Alpha']);

    try {
        $path = parsedBootAddCommand($project, $namespace, 'Doomed', 'parsed:doomed');
        parsedBootApplication($project);
        unlink($path);

        $app = parsedBootApplication($project);
        $stored = json_decode(
            (string) file_get_contents(parsedBootStorePath($project)),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        expect($app->commandRegistry->has('parsed:doomed'))->toBeFalse()
            ->and(array_keys(ParsedFiles::all()))->toBe(["$project/app/demo/src/Alpha.php"])
            ->and(array_keys($stored['files']))->toBe(['app/demo/src/Alpha.php']);
    } finally {
        parsedBootRemoveDirectory($project);
        $restore();
    }
});

it('does not share parsed names between two boots in one process', function (): void {
    $restore = parsedBootEnv();
    $id = bin2hex(random_bytes(8));
    $first = parsedBootCreateProject("ParsedBootFirst$id", ['Alpha', 'Beta']);
    $second = parsedBootCreateProject("ParsedBootSecond$id", ['Gamma']);

    try {
        parsedBootApplication($first);
        $firstPaths = array_keys(ParsedFiles::all());

        parsedBootApplication($second);

        expect($firstPaths)->toContain("$first/app/demo/src/Alpha.php", "$first/app/demo/src/Beta.php")
            ->and(array_keys(ParsedFiles::all()))->toBe(["$second/app/demo/src/Gamma.php"])
            ->and(ParsedFiles::parseCount())->toBe(1);
    } finally {
        parsedBootRemoveDirectory($first);
        parsedBootRemoveDirectory($second);
        $restore();
    }
});

it(
    'sees a class renamed in a file between two boots in one process when the size and modified time are the same',
    function (): void {
        $restore = parsedBootEnv();
        $namespace = 'ParsedBootRename' . bin2hex(random_bytes(8));
        $project = parsedBootCreateProject($namespace, ['Before']);

        try {
            parsedBootApplication($project);
            $path = array_keys(ParsedFiles::all())[0];
            $modifiedTime = filemtime($path);
            $size = filesize($path);

            // "Latest" is as long as "Before", so the size stays the same
            file_put_contents($path, str_replace('Before {}', 'Latest {}', (string) file_get_contents($path)));
            touch($path, $modifiedTime);
            clearstatcache(true, $path);
            $rewritten = [filemtime($path), filesize($path)];

            parsedBootApplication($project);

            expect($rewritten)->toBe([$modifiedTime, $size])
                ->and(new ClassFileParser()->extractClassNames($path))->toBe(["$namespace\\Latest"]);
        } finally {
            parsedBootRemoveDirectory($project);
            $restore();
        }
    },
);
