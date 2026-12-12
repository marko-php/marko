<?php

declare(strict_types=1);

use Marko\Config\ConfigRepositoryInterface;
use Marko\Core\Application;
use Marko\Core\Exceptions\BindingConflictException;
use Marko\Core\Exceptions\BindingException;
use Marko\Core\Module\ModuleManifest;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Tests\PackageApps\PackageApp;
use Marko\Tests\PackageApps\PackageCase;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\SkippedWithMessageException;
use Psr\Clock\ClockInterface;

require_once __DIR__ . '/support.php';

pest()->group('package-apps');

it('fails when two packages bind the same interface', function (): void {
    $case = new PackageCase(use: fn () => null);

    expect(fn () => PackageApp::bootsAlone('conflict-b', $case))
        ->toThrow(BindingConflictException::class, ClockInterface::class);
});

it('fails when a package uses a module it does not require', function (): void {
    $case = new PackageCase(use: fn () => null);

    expect(fn () => PackageApp::bootsAlone('missing-requirement', $case))
        ->toThrow(BindingException::class, ConfigRepositoryInterface::class);
});

/**
 * Everything the harness promises to put back.
 *
 * @return array<string, mixed>
 */
function harnessState(): array
{
    return [
        '$_ENV' => $_ENV,
        'getenv()' => getenv(),
        '$_SERVER' => $_SERVER,
        '$_GET' => $_GET,
        '$_POST' => $_POST,
        '$_COOKIE' => $_COOKIE,
        '$_SESSION' => $_SESSION ?? null,
        'session status' => session_status(),
        'error handler' => get_error_handler(),
        'exception handler' => get_exception_handler(),
        'autoloaders' => count(spl_autoload_functions()),
        'display_errors' => ini_get('display_errors'),
        'working directory' => getcwd(),
        'output buffer level' => ob_get_level(),
    ];
}

/**
 * @param array<string, mixed> $before
 */
function expectHarnessStateRestored(
    array $before,
): void {
    $after = harnessState();

    foreach ($before as $what => $value) {
        // Values stay out of the message: $_ENV and getenv() hold secrets
        $changed = is_array($value)
            ? implode(', ', harnessChangedKeys($value, $after[$what]))
            : '';

        Assert::assertTrue($value === $after[$what], "The harness did not restore $what. Changed keys: $changed");
    }
}

/**
 * @param array<array-key, mixed> $before
 * @param array<array-key, mixed> $after
 * @return list<string>
 */
function harnessChangedKeys(
    array $before,
    array $after,
): array {
    return array_values(array_filter(
        array_unique([...array_keys($before), ...array_keys($after)]),
        fn (int|string $key): bool => ($before[$key] ?? null) !== ($after[$key] ?? null),
    ));
}

/**
 * A case that links errors-simple, which installs handlers of its own, and
 * changes everything the harness restores.
 */
function harnessChangingCase(): PackageCase
{
    return new PackageCase(
        use: function (Application $app): void {
            $_ENV['HARNESS_PROBE'] = 'changed';
            putenv('HARNESS_PROBE=changed');
            $_SERVER['HARNESS_PROBE'] = 'changed';
            $_GET['harness_probe'] = 'changed';
            $_POST['harness_probe'] = 'changed';
            $_COOKIE['harness_probe'] = 'changed';
            $savePath = ini_get('session.save_path');
            session_start(
                ['save_path' => dirname($app->vendorPath) . '/storage', 'use_cookies' => false, 'cache_limiter' => ''],
            );
            ini_set('session.save_path', $savePath);
            $_SESSION['harness_probe'] = 'changed';
            set_error_handler(fn (): bool => false);
            set_exception_handler(fn (): null => null);
            spl_autoload_register(fn (string $class): null => null);
            ini_set('display_errors', '0');
        },
        with: ['errors-simple'],
    );
}

it('restores the environment and the error handlers after a case', function (): void {
    ini_set('display_errors', '1');
    $before = harnessState();

    PackageApp::uses('clock', harnessChangingCase());

    expectHarnessStateRestored($before);
});

it('restores the environment and the error handlers when a boot fails', function (): void {
    ini_set('display_errors', '1');
    $before = harnessState();
    $case = new PackageCase(
        use: fn () => null,
        with: ['errors-simple', 'conflict-b'],
    );

    // A failed boot leaves the bootstrap exception handler installed
    expect(fn () => PackageApp::uses('clock', $case))->toThrow(BindingConflictException::class);

    expectHarnessStateRestored($before);
});

/**
 * Run $callback with real environment variables set in both places, then put
 * them back.
 *
 * @param array<string, ?string> $variables A null value removes the variable
 */
function withHarnessRealEnvironment(
    array $variables,
    Closure $callback,
): void {
    $saved = [];

    foreach ($variables as $name => $value) {
        $saved[$name] = [$_ENV[$name] ?? null, getenv($name)];
        unset($_ENV[$name]);
        putenv($name);

        if ($value !== null) {
            $_ENV[$name] = $value;
            putenv("$name=$value");
        }
    }

    try {
        $callback();
    } finally {
        foreach ($saved as $name => [$env, $process]) {
            unset($_ENV[$name]);
            putenv($name);

            if ($env !== null) {
                $_ENV[$name] = $env;
            }

            if ($process !== false) {
                putenv("$name=$process");
            }
        }
    }
}

it('applies the environment of a case over the real environment', function (): void {
    $seen = [];
    $restored = [];
    $case = new PackageCase(
        use: function (Application $app) use (&$seen): void {
            $seen = [
                'case variable in $_ENV' => $_ENV['HARNESS_REAL'] ?? null,
                'case variable in getenv()' => getenv('HARNESS_REAL'),
                'app environment' => $_ENV['APP_ENV'] ?? null,
                'MARKO_ENV' => $_ENV['MARKO_ENV'] ?? getenv('MARKO_ENV'),
                'DISCOVERY_CACHE_ENABLED' => $_ENV['DISCOVERY_CACHE_ENABLED'] ?? getenv('DISCOVERY_CACHE_ENABLED'),
                'DISCOVERY_CACHE_PATH' => $_ENV['DISCOVERY_CACHE_PATH'] ?? getenv('DISCOVERY_CACHE_PATH'),
            ];
        },
        env: ['HARNESS_REAL' => 'from the case'],
    );

    withHarnessRealEnvironment(
        [
            'HARNESS_REAL' => 'from the shell',
            'APP_ENV' => 'production',
            'MARKO_ENV' => 'production',
            'DISCOVERY_CACHE_ENABLED' => 'false',
            'DISCOVERY_CACHE_PATH' => '/elsewhere',
        ],
        function () use ($case, &$restored): void {
            PackageApp::uses('clock', $case);

            $restored = [$_ENV['HARNESS_REAL'], getenv('HARNESS_REAL'), $_ENV['APP_ENV'], getenv('MARKO_ENV')];
        },
    );

    expect($restored)->toBe(['from the shell', 'from the shell', 'production', 'production'])
        ->and($seen)->toBe([
            'case variable in $_ENV' => 'from the case',
            'case variable in getenv()' => 'from the case',
            'app environment' => 'testing',
            'MARKO_ENV' => false,
            'DISCOVERY_CACHE_ENABLED' => false,
            'DISCOVERY_CACHE_PATH' => false,
        ]);
});

it('rejects a case that runs in a development environment', function (): void {
    $case = new PackageCase(
        use: fn () => null,
        env: ['APP_ENV' => 'local'],
    );

    expect(fn () => PackageApp::uses('clock', $case))
        ->toThrow(RuntimeException::class, 'withIntegrationAppEnv()');
});

it('removes the project after a case', function (): void {
    $projects = [];
    $record = function (Application $app) use (&$projects): void {
        $project = dirname($app->vendorPath);
        $projects[] = [$project, is_dir($project)];
    };

    PackageApp::uses('clock', new PackageCase(use: $record));
    expect(fn () => PackageApp::uses('clock', new PackageCase(
        use: function (Application $app) use ($record): never {
            $record($app);

            throw new RuntimeException('The case failed');
        },
    )))->toThrow(RuntimeException::class, 'The case failed')
        ->and($projects)->toHaveCount(2);

    foreach ($projects as [$project, $existedDuringTheCase]) {
        expect($existedDuringTheCase)->toBeTrue()
            ->and(file_exists($project))->toBeFalse();
    }
});

it('runs a case from inside its project directory', function (): void {
    $before = getcwd();
    $seen = [];

    PackageApp::uses('clock', new PackageCase(
        use: function (Application $app) use (&$seen): void {
            // On macOS the temporary folder is a symlink, so getcwd() is the resolved path
            $seen = [getcwd(), realpath(dirname($app->vendorPath))];
        },
    ));

    expect($seen[0])->not->toBeFalse()
        ->and($seen[0])->toBe($seen[1])
        ->and(getcwd())->toBe($before);
});

it('closes the output buffers a case leaves open', function (): void {
    $level = ob_get_level();

    // marko/debugbar opens a buffer at boot and never closes it
    PackageApp::uses('clock', new PackageCase(use: function (): void {
        ob_start();
        ob_start();
    }));

    expect(ob_get_level())->toBe($level);

    // A case that closes one buffer closes the harness's own, not the test runner's
    PackageApp::uses('clock', new PackageCase(use: function (): void {
        ob_end_clean();
    }));

    expect(ob_get_level())->toBe($level);
});

it('reads the cached config before a case changes the environment', function (): void {
    $seen = null;
    $case = new PackageCase(
        use: function (Application $app) use (&$seen): void {
            // The first read of the config happens inside another environment
            $seen = withIntegrationAppEnv(
                'local',
                fn (): string => $app->container->get(ConfigRepositoryInterface::class)->getString(
                    'probe.environment',
                ),
            );
        },
        with: ['config'],
        files: [
            'config/probe.php' => <<<'PHP'
                <?php

                declare(strict_types=1);

                use Marko\Config\Env;

                return ['environment' => Env::string('APP_ENV', 'none')];
                PHP,
        ],
    );

    PackageApp::usesFromCache('clock', $case);

    expect($seen)->toBe('testing');
});

it('runs a project script in its own process', function (): void {
    $result = [];
    $project = '';
    $case = new PackageCase(
        use: function (Application $app) use (&$result, &$project): void {
            $project = (string) realpath(dirname($app->vendorPath));
            $result = runPackageAppScript('script.php');
        },
        env: ['HARNESS_CASE' => 'visible'],
        files: [
            'script.php' => <<<'PHP'
                <?php

                declare(strict_types=1);

                echo json_encode([
                    'pid' => getmypid(),
                    'cwd' => getcwd(),
                    'variable' => getenv('HARNESS_CASE'),
                ]);
                fwrite(STDERR, 'something went wrong');
                exit(3);
                PHP,
        ],
    );

    PackageApp::uses('clock', $case);

    $output = json_decode($result['stdout'], true);

    expect($result['exitCode'])->toBe(3)
        ->and($result['stderr'])->toBe('something went wrong')
        ->and($output['pid'])->not->toBe(getmypid())
        ->and($output['cwd'])->toBe($project)
        ->and($output['variable'])->toBe('visible');
});

it('fails when the package booted alone is not a module of the app', function (): void {
    // marko/env boots as a library, but it is not a module
    expect(fn () => PackageApp::bootsAlone('env', new PackageCase(use: fn () => null)))
        ->toThrow(AssertionFailedError::class, 'marko/env');
});

it('links the packages of a case next to core, cli and routing', function (string $check): void {
    $modules = [];
    $case = new PackageCase(
        use: function (Application $app) use (&$modules): void {
            $modules = array_map(fn (ModuleManifest $module): string => $module->name, $app->modules);
        },
        with: ['errors-simple'],
    );

    PackageApp::$check('clock', $case);

    expect($modules)->toContain(
        'marko/clock',
        'marko/errors-simple',
        'marko/core',
        'marko/cli',
        'marko/routing',
        'marko/config',
    );
})->with(['uses', 'usesFromCache']);

it('names the package that needs a package nobody provides', function (): void {
    $case = new PackageCase(
        use: fn () => null,
        with: ['no-such-package'],
    );
    $message = '';

    try {
        PackageApp::uses('clock', $case);
    } catch (RuntimeException $exception) {
        $message = $exception->getMessage();
    }

    expect($message)->toContain('marko/no-such-package')
        ->toContain('marko/clock');
});

it('builds an app module with its own classes and wiring', function (): void {
    $seen = [];
    $case = new PackageCase(
        use: function (Application $app) use (&$seen): void {
            $seen = [
                array_map(fn (ModuleManifest $module): string => $module->name, $app->modules),
                $app->container->get(ClockInterface::class)::class,
            ];
        },
        files: [
            ...packageAppModule('HarnessAppModule\\', <<<'PHP'
                <?php

                declare(strict_types=1);

                use HarnessAppModule\FixedClock;
                use Psr\Clock\ClockInterface;

                return ['bindings' => [ClockInterface::class => FixedClock::class]];
                PHP),
            'app/package-app/src/FixedClock.php' => <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace HarnessAppModule;

                use DateTimeImmutable;
                use Psr\Clock\ClockInterface;

                class FixedClock implements ClockInterface
                {
                    public function now(): DateTimeImmutable
                    {
                        return new DateTimeImmutable('2020-01-01');
                    }
                }
                PHP,
        ],
    );

    PackageApp::uses('config', $case);

    expect($seen[0])->toContain('app/package-app')
        ->and($seen[1])->toBe('HarnessAppModule\\FixedClock');
});

it('leaves out module.php when an app module has none', function (): void {
    expect(array_keys(packageAppModule('HarnessAppModule\\')))->toBe(['app/package-app/composer.json']);
});

it('skips a case whose PHP extension is missing, and fails it in CI', function (): void {
    $case = new PackageCase(
        use: fn () => null,
        requiresExtension: 'harness_missing_extension',
    );

    withHarnessRealEnvironment(
        ['CI' => null],
        fn () => expect(fn () => requirePackageExtension('clock', $case))
            ->toThrow(SkippedWithMessageException::class, 'harness_missing_extension'),
    );
    withHarnessRealEnvironment(
        ['CI' => 'true'],
        fn () => expect(fn () => requirePackageExtension('clock', $case))
            ->toThrow(AssertionFailedError::class, 'harness_missing_extension'),
    );
});

it('runs a case whose PHP extension is loaded or not required', function (): void {
    withHarnessRealEnvironment(
        ['CI' => 'true'],
        function (): void {
            requirePackageExtension('clock', new PackageCase(use: fn () => null));
            requirePackageExtension('clock', new PackageCase(use: fn () => null, requiresExtension: 'json'));
        },
    );

    expect(extension_loaded('json'))->toBeTrue();
});

it('migrates the database of an app outside development', function (): void {
    $tables = [];
    $case = new PackageCase(
        use: function (Application $app) use (&$tables): void {
            migratePackageApp($app);

            $tables = array_column(
                $app->container->get(ConnectionInterface::class)->query(
                    "SELECT name FROM sqlite_master WHERE type = 'table'",
                ),
                'name',
            );
        },
        with: ['database-sqlite'],
        files: [
            'config/database.php' => <<<'PHP'
                <?php

                declare(strict_types=1);

                return ['driver' => 'sqlite', 'database' => 'storage/harness.sqlite'];
                PHP,
            ...packageAppModule('HarnessMigration\\'),
            'app/package-app/src/Entity/Widget.php' => <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace HarnessMigration\Entity;

                use Marko\Database\Attributes\Column;
                use Marko\Database\Attributes\Table;
                use Marko\Database\Entity\Entity;

                #[Table('harness_widgets')]
                class Widget extends Entity
                {
                    #[Column(primaryKey: true, autoIncrement: true)]
                    public ?int $id = null;
                }
                PHP,
        ],
    );

    PackageApp::uses('database', $case);

    expect($tables)->toContain('harness_widgets');
});

it('cleans up fully when the shutdown of an app fails', function (): void {
    ini_set('display_errors', '1');
    $before = harnessState();
    $project = '';
    $case = new PackageCase(
        use: function (Application $app) use (&$project): void {
            $project = dirname($app->vendorPath);
            $_ENV['HARNESS_PROBE'] = 'changed';
        },
        files: packageAppModule('HarnessShutdown\\', <<<'PHP'
            <?php

            declare(strict_types=1);

            return ['shutdown' => function (): never {
                throw new RuntimeException('The shutdown failed');
            }];
            PHP),
    );

    expect(fn () => PackageApp::uses('clock', $case))
        ->toThrow(RuntimeException::class, 'The shutdown failed')
        ->and(file_exists($project))->toBeFalse();

    expectHarnessStateRestored($before);
});

it('reports the failure of a case before the failure of a shutdown', function (): void {
    $case = new PackageCase(
        use: function (): never {
            throw new LogicException('The case failed');
        },
        files: packageAppModule('HarnessShutdown\\', <<<'PHP'
            <?php

            declare(strict_types=1);

            return ['shutdown' => function (): never {
                throw new RuntimeException('The shutdown failed');
            }];
            PHP),
    );

    expect(fn () => PackageApp::uses('clock', $case))->toThrow(LogicException::class, 'The case failed');
});

it('sets the handlers again when a case removed them', function (): void {
    $exceptionHandler = fn (Throwable $throwable): null => null;
    set_exception_handler($exceptionHandler);
    $errorHandler = get_error_handler();

    try {
        PackageApp::uses('clock', new PackageCase(use: function (): void {
            restore_error_handler();
            restore_exception_handler();
        }));

        expect(get_error_handler())->toBe($errorHandler)
            ->and(get_exception_handler())->toBe($exceptionHandler);
    } finally {
        restore_exception_handler();
    }
});
