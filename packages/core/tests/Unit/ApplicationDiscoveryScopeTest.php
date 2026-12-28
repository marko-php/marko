<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Core\Discovery\ClassFileParser;
use Marko\Core\Discovery\DiscoveryScope;

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

/**
 * Set APP_ENV to testing and clear the other keys that steer a boot, in both $_ENV and the real environment.
 * Returns a closure that restores the original values.
 */
function scopeBootEnv(): Closure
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

    $_ENV['APP_ENV'] = 'testing';
    putenv('APP_ENV=testing');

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
 * Create a temp project with two app modules, so with two source directories and seven PHP files:
 * a command, an observer, a plugin and its target, and a preference and the class it replaces in
 * app/demo, and one plain class in app/extra.
 *
 * @return string The base path of the project
 */
function scopeBootCreateProject(): string
{
    $id = bin2hex(random_bytes(8));
    $namespace = "ScopeBoot$id";
    $basePath = sys_get_temp_dir() . "/marko-scope-boot-$id";
    mkdir("$basePath/vendor", 0755, true);

    scopeBootCreateModule($basePath, 'demo', $namespace, [
        'Greeter' => 'class Greeter { public function greet(): string { return "hi"; } }',
        'GreeterPlugin' => <<<'PHP'
            #[\Marko\Core\Attributes\Plugin(target: Greeter::class)]
            class GreeterPlugin
            {
                #[\Marko\Core\Attributes\Before]
                public function greet(): null
                {
                    return null;
                }
            }
            PHP,
        'Mailer' => 'class Mailer {}',
        'QuietMailer' => <<<'PHP'
            #[\Marko\Core\Attributes\Preference(replaces: Mailer::class)]
            class QuietMailer extends Mailer {}
            PHP,
        'BootedObserver' => <<<'PHP'
            #[\Marko\Core\Attributes\Observer(event: \Marko\Core\Event\ApplicationBooted::class)]
            class BootedObserver
            {
                public function handle(\Marko\Core\Event\ApplicationBooted $event): void {}
            }
            PHP,
        'GreetCommand' => <<<'PHP'
            #[\Marko\Core\Attributes\Command(name: 'scope:greet')]
            class GreetCommand implements \Marko\Core\Command\CommandInterface
            {
                public function execute(
                    \Marko\Core\Command\Input $input,
                    \Marko\Core\Command\Output $output,
                ): int {
                    return 0;
                }
            }
            PHP,
    ]);
    scopeBootCreateModule($basePath, 'extra', "{$namespace}Extra", ['Plain' => 'class Plain {}']);

    return $basePath;
}

/**
 * @param array<string, string> $classes Class declarations keyed by class name
 */
function scopeBootCreateModule(
    string $basePath,
    string $name,
    string $namespace,
    array $classes,
): void {
    $modulePath = "$basePath/app/$name";
    mkdir("$modulePath/src", 0755, true);
    file_put_contents("$modulePath/composer.json", json_encode([
        'name' => "app/$name",
        'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
        'extra' => ['marko' => ['module' => true]],
    ], JSON_THROW_ON_ERROR));

    foreach ($classes as $className => $declaration) {
        file_put_contents(
            "$modulePath/src/$className.php",
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace $namespace;\n\n$declaration\n",
        );
    }
}

/**
 * Add a command to a module of a temp project, in the namespace the module declares.
 */
function scopeBootAddCommand(
    string $basePath,
    string $module,
    string $className,
    string $commandName,
): void {
    $composer = json_decode(
        (string) file_get_contents("$basePath/$module/composer.json"),
        true,
        flags: JSON_THROW_ON_ERROR,
    );
    $namespace = rtrim((string) array_key_first($composer['autoload']['psr-4']), '\\');

    file_put_contents("$basePath/$module/src/$className.php", <<<PHP
        <?php

        declare(strict_types=1);

        namespace $namespace;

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
        PHP);
}

function scopeBootRemoveDirectory(
    string $directory,
): void {
    foreach (array_diff(scandir($directory), ['.', '..']) as $item) {
        $path = "$directory/$item";

        if (is_dir($path)) {
            scopeBootRemoveDirectory($path);
        } else {
            unlink($path);
        }
    }

    rmdir($directory);
}

function scopeBootApplication(
    string $basePath,
): Application {
    return new Application("$basePath/vendor", "$basePath/modules", "$basePath/app");
}

/**
 * Boot the project and shut the application down again.
 */
function scopeBootRun(
    string $basePath,
): Application {
    $app = scopeBootApplication($basePath);
    $app->initialize();
    $app->shutdown();

    return $app;
}

afterEach(function (): void {
    DiscoveryScope::close();
});

// ---------------------------------------------------------------------------
// Tests
// ---------------------------------------------------------------------------

it('walks each module directory at most once during one boot', function (): void {
    $restore = scopeBootEnv();
    $project = scopeBootCreateProject();

    try {
        // Counts start at zero, and no scope is open going into the boot
        DiscoveryScope::open();
        DiscoveryScope::close();

        $app = scopeBootRun($project);

        expect($app->commandRegistry->has('scope:greet'))->toBeTrue()
            ->and(DiscoveryScope::walkCount())->toBe(2);
    } finally {
        scopeBootRemoveDirectory($project);
        $restore();
    }
});

it('reads each file at most once during one boot', function (): void {
    $restore = scopeBootEnv();
    $project = scopeBootCreateProject();

    try {
        DiscoveryScope::open();
        DiscoveryScope::close();

        scopeBootRun($project);

        expect(DiscoveryScope::readCount())->toBe(7);
    } finally {
        scopeBootRemoveDirectory($project);
        $restore();
    }
});

it('holds no listings or sources after boot', function (): void {
    $restore = scopeBootEnv();
    $project = scopeBootCreateProject();

    try {
        scopeBootRun($project);
        $file = "$project/app/demo/src/Greeter.php";
        $readsBefore = DiscoveryScope::readCount();

        new ClassFileParser()->readSource($file);
        new ClassFileParser()->readSource($file);

        expect(DiscoveryScope::isOpen())->toBeFalse()
            ->and(DiscoveryScope::readCount() - $readsBefore)->toBe(2);
    } finally {
        scopeBootRemoveDirectory($project);
        $restore();
    }
});

it('closes the scope when the boot throws', function (): void {
    $restore = scopeBootEnv();
    $project = scopeBootCreateProject();
    $app = scopeBootApplication($project);
    $openDuringBoot = false;
    // Called in the middle of boot, after the first scans have filled the scope
    $fail = function () use (&$openDuringBoot): never {
        $openDuringBoot = DiscoveryScope::isOpen();

        throw new RuntimeException('boot failed');
    };

    try {
        expect(fn () => $app->initialize(configure: $fail))->toThrow(RuntimeException::class, 'boot failed')
            ->and($openDuringBoot)->toBeTrue()
            ->and(DiscoveryScope::isOpen())->toBeFalse();
    } finally {
        $app->bootstrapErrorHandler->unregister();
        scopeBootRemoveDirectory($project);
        $restore();
    }
});

it('shares nothing between two boots in one process', function (): void {
    $restore = scopeBootEnv();
    $project = scopeBootCreateProject();

    try {
        scopeBootRun($project);
        $firstCounts = [DiscoveryScope::walkCount(), DiscoveryScope::readCount()];
        scopeBootAddCommand($project, 'app/extra', 'LateCommand', 'scope:late');

        $app = scopeBootRun($project);

        // The second boot walks and reads everything again, so it sees the file added since the first
        expect($firstCounts)->toBe([2, 7])
            ->and($app->commandRegistry->has('scope:late'))->toBeTrue()
            ->and([DiscoveryScope::walkCount(), DiscoveryScope::readCount()])->toBe([2, 8])
            ->and(DiscoveryScope::isOpen())->toBeFalse();
    } finally {
        scopeBootRemoveDirectory($project);
        $restore();
    }
});
