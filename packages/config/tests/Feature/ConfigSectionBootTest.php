<?php

declare(strict_types=1);

namespace Marko\Config\Tests\Feature\ConfigSectionBoot;

use Closure;
use Marko\Config\ConfigRepositoryInterface;
use Marko\Config\Discovery\ConfigSectionDiscovery;
use Marko\Config\Exceptions\ConfigException;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Config\Exceptions\ConfigSectionException;
use Marko\Core\Application;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Discovery\CachedDiscovery;
use Marko\Core\Module\ModuleManifest;
use Marko\Testing\Console\TestConsole;
use RuntimeException;
use Throwable;

/**
 * What the helpers of this file created and changed, undone by configSectionBootRelease().
 */
class ConfigSectionBootLedger
{
    /** @var list<Application> */
    public static array $apps = [];

    /** @var list<string> */
    public static array $bases = [];

    /** @var array<string, array{0: mixed, 1: string|false}> */
    public static array $savedEnv = [];
}

/**
 * Clear the environment variables that steer the boot, remember them for configSectionBootRelease(),
 * and make the environment a production one, which is the only one that boots from the discovery cache.
 */
function configSectionBootIsolateEnv(): void
{
    foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
        ConfigSectionBootLedger::$savedEnv[$key] = [
            array_key_exists($key, $_ENV) ? $_ENV[$key] : null,
            getenv($key),
        ];
        unset($_ENV[$key]);
        putenv($key);
    }

    $_ENV['APP_ENV'] = 'production';
}

/**
 * Shut every application down, delete every project and restore the environment.
 */
function configSectionBootRelease(): void
{
    foreach (ConfigSectionBootLedger::$apps as $app) {
        $app->shutdown();
    }

    foreach (ConfigSectionBootLedger::$bases as $base) {
        configSectionBootCleanup($base);
    }

    foreach (ConfigSectionBootLedger::$savedEnv as $key => [$env, $process]) {
        unset($_ENV[$key]);
        putenv($key);

        if ($env !== null) {
            $_ENV[$key] = $env;
        }

        if ($process !== false) {
            putenv("$key=$process");
        }
    }

    ConfigSectionBootLedger::$apps = [];
    ConfigSectionBootLedger::$bases = [];
    ConfigSectionBootLedger::$savedEnv = [];
}

/**
 * Delete a project built by configSectionBootProject(). Symlinks are unlinked, never followed.
 */
function configSectionBootCleanup(
    string $path,
): void {
    if (
        is_link($path)
        || is_file($path)
    ) {
        unlink($path);

        return;
    }

    if (!is_dir($path)) {
        return;
    }

    foreach (scandir($path) ?: [] as $item) {
        if (
            $item !== '.'
            && $item !== '..'
        ) {
            configSectionBootCleanup("$path/$item");
        }
    }

    rmdir($path);
}

/**
 * The source of a class with one constructor, after the header configSectionBootProject() writes.
 *
 * @param string|null $section The name of the #[ConfigSection] attribute; null for a nameless one, 'none' for no attribute
 * @param string|null $parameters The promoted constructor parameters; null for a class without a constructor
 * @param string|null $replaces A class of the same module to extend and to replace through a Preference
 */
function configSectionBootClass(
    ?string $section,
    string $class,
    ?string $parameters = 'public string $host',
    ?string $replaces = null,
): string {
    $preference = $replaces === null ? '' : "#[Preference(replaces: $replaces::class)]\n";
    $attribute = match ($section) {
        null => "#[ConfigSection]\n",
        'none' => '',
        default => "#[ConfigSection('$section')]\n",
    };
    $extends = $replaces === null ? '' : " extends $replaces";
    $constructor = $parameters === null ? '' : "    public function __construct(\n        $parameters,\n    ) {}\n";

    return "$preference{$attribute}readonly class $class$extends\n{\n$constructor}\n";
}

/**
 * Build a project whose vendor/marko packages link to this monorepo, with one app module per key of
 * $modules, in a namespace unique to the project, and root config files.
 *
 * @param array<string, array<string, string>> $modules Module name => class name => source after the header
 * @param array<string, array<string, mixed>> $config File name without extension => the array the file returns
 * @param list<string> $packages The packages to link
 * @return array{base: string, namespace: string} Module classes are in "$namespace\\" . ucfirst(module name)
 */
function configSectionBootProject(
    array $modules,
    array $config = [],
    array $packages = ['core', 'routing', 'config'],
): array {
    $root = dirname(__DIR__, 4);
    $id = bin2hex(random_bytes(6));
    $namespace = "ConfigSectionBoot$id";
    $base = sys_get_temp_dir() . "/marko-config-section-boot-$id";
    ConfigSectionBootLedger::$bases[] = $base;

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);

    foreach ($packages as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    foreach ($config as $file => $values) {
        file_put_contents("$base/config/$file.php", '<?php return ' . var_export($values, true) . ';');
    }

    foreach ($modules as $module => $classes) {
        $moduleNamespace = "$namespace\\" . ucfirst($module);
        mkdir("$base/app/$module/src", 0755, true);

        file_put_contents("$base/app/$module/composer.json", json_encode([
            'name' => "app/$module",
            'autoload' => ['psr-4' => ["$moduleNamespace\\" => 'src/']],
            'extra' => ['marko' => ['module' => true]],
        ], JSON_THROW_ON_ERROR));

        $header = "<?php\n\ndeclare(strict_types=1);\n\nnamespace $moduleNamespace;\n\n"
            . "use Marko\\Config\\Attributes\\ConfigSection;\nuse Marko\\Core\\Attributes\\Preference;\n\n";

        foreach ($classes as $class => $source) {
            file_put_contents("$base/app/$module/src/$class.php", $header . $source);
        }
    }

    return ['base' => $base, 'namespace' => $namespace];
}

/**
 * An application for the project, shut down by configSectionBootRelease(). Not booted yet.
 */
function configSectionBootApplication(
    string $base,
): Application {
    $app = new Application(
        vendorPath: "$base/vendor",
        modulesPath: "$base/modules",
        appPath: "$base/app",
    );
    ConfigSectionBootLedger::$apps[] = $app;

    return $app;
}

/**
 * Boot the project from live discovery.
 */
function configSectionBootLive(
    string $base,
    ?Closure $configure = null,
): Application {
    $app = configSectionBootApplication($base);
    $app->initialize(false, $configure);

    return $app;
}

/**
 * Boot the project from live discovery and return the exception the boot throws.
 */
function configSectionBootFailure(
    string $base,
): Throwable {
    $app = configSectionBootApplication($base);

    try {
        $app->initialize(false);
    } catch (Throwable $exception) {
        return $exception;
    } finally {
        // A failed boot leaves the bootstrap error handler installed for the uncaught exception
        $app->bootstrapErrorHandler->unregister();
    }

    throw new RuntimeException('The boot did not throw');
}

describe('config section discovery', function (): void {
    beforeEach(function (): void {
        configSectionBootIsolateEnv();
    });

    afterEach(function (): void {
        configSectionBootRelease();
    });

    it('finds the classes with a named section in every module', function (): void {
        $project = configSectionBootProject([
            'shop' => [
                'ShopSection' => configSectionBootClass('shop', 'ShopSection'),
                'PagerSection' => configSectionBootClass(null, 'PagerSection', 'public int $size'),
                'ShopService' => "class ShopService {}\n",
            ],
            'blog' => [
                'BlogSection' => configSectionBootClass('blog', 'BlogSection'),
            ],
        ]);
        $modules = array_map(
            fn (string $module): ModuleManifest => new ModuleManifest(
                name: "app/$module",
                version: '1.0.0',
                path: "{$project['base']}/app/$module",
            ),
            ['shop', 'blog'],
        );

        $found = new ConfigSectionDiscovery()->discover($modules);
        sort($found);

        expect($found)->toBe([
            $project['namespace'] . '\Blog\BlogSection',
            $project['namespace'] . '\Shop\ShopSection',
        ]);
    });
});

describe('config section boot check', function (): void {
    beforeEach(function (): void {
        configSectionBootIsolateEnv();
    });

    afterEach(function (): void {
        configSectionBootRelease();
    });

    it(
        'stops the boot when a section class misses a required key or has a value of the wrong type',
        function (): void {
            $shop = ['ShopSection' => configSectionBootClass(
                'shop',
                'ShopSection',
                'public string $host, public int $port',
            )];
            $missing = configSectionBootProject(['shop' => $shop], ['shop' => ['host' => 'localhost']]);
            $wrongType = configSectionBootProject(
                ['shop' => $shop],
                ['shop' => ['host' => 'localhost', 'port' => 'abc']],
            );
            $emptySecret = configSectionBootProject(
                ['shop' => ['SecretSection' => configSectionBootClass(
                    'shop',
                    'SecretSection',
                    'public string $secret',
                )]],
                ['shop' => ['secret' => '']],
            );

            $missingFailure = configSectionBootFailure($missing['base']);
            $wrongTypeFailure = configSectionBootFailure($wrongType['base']);
            $app = configSectionBootLive($emptySecret['base']);

            expect($missingFailure)->toBeInstanceOf(ConfigNotFoundException::class)
                ->and($missingFailure->getMessage())->toContain('shop.port')
                ->and($wrongTypeFailure)->toBeInstanceOf(ConfigException::class)
                ->and($wrongTypeFailure->getMessage())->toContain('shop.port')
                ->and($app->container->resolvedInstances())
                ->not->toHaveKey($emptySecret['namespace'] . '\Shop\SecretSection');
        },
    );

    it('does not build the config repository at boot when no module has a section class', function (): void {
        $project = configSectionBootProject(['shop' => ['ShopService' => "class ShopService {}\n"]]);

        $app = configSectionBootLive($project['base']);

        expect($app->container->resolvedInstances())->not->toHaveKey(ConfigRepositoryInterface::class);
    });

    it('checks the section of the Preference instead of the class it replaces', function (): void {
        $project = configSectionBootProject(
            [
                'shop' => [
                    'ShopSection' => configSectionBootClass('shop', 'ShopSection'),
                    'CustomShopSection' => configSectionBootClass(
                        'custom',
                        'CustomShopSection',
                        'public string $address',
                        replaces: 'ShopSection',
                    ),
                ],
            ],
            ['custom' => ['address' => 'elsewhere']],
        );

        $app = configSectionBootLive($project['base']);

        expect($app->container->resolvedInstances())->not->toHaveKey($project['namespace'] . '\Shop\ShopSection');
    });

    it(
        'stops the boot when a Preference inherits the constructor of a section class but not its attribute',
        function (): void {
            $inheriting = configSectionBootProject(
                [
                    'shop' => [
                        'ShopSection' => configSectionBootClass('shop', 'ShopSection'),
                        'InheritingSection' => configSectionBootClass(
                            'none',
                            'InheritingSection',
                            null,
                            replaces: 'ShopSection',
                        ),
                    ],
                ],
                ['shop' => ['host' => 'localhost']],
            );
            $own = configSectionBootProject(
                [
                    'shop' => [
                        'ShopSection' => configSectionBootClass('shop', 'ShopSection'),
                        'OwnSection' => configSectionBootClass(
                            'none',
                            'OwnSection',
                            'public string $address',
                            replaces: 'ShopSection',
                        ),
                    ],
                ],
            );

            /** @var ConfigSectionException $failure */
            $failure = configSectionBootFailure($inheriting['base']);
            $app = configSectionBootLive($own['base']);

            expect($failure)->toBeInstanceOf(ConfigSectionException::class)
                ->and($failure->getMessage())
                ->toContain($inheriting['namespace'] . '\Shop\InheritingSection')
                ->toContain($inheriting['namespace'] . '\Shop\ShopSection')
                ->and($failure->getSuggestion())->toContain("#[ConfigSection('shop')]")
                ->and($app)->toBeInstanceOf(Application::class);
        },
    );

    it('warns that a getter the Preference overrides is not called', function (): void {
        $inheriting = configSectionBootProject(
            [
                'shop' => [
                    'ShopSection' => configSectionBootClass('shop', 'ShopSection'),
                    'InheritingSection' => configSectionBootClass(
                        'none',
                        'InheritingSection',
                        null,
                        replaces: 'ShopSection',
                    ),
                ],
            ],
            ['shop' => ['host' => 'localhost']],
        );

        /** @var ConfigSectionException $failure */
        $failure = configSectionBootFailure($inheriting['base']);

        expect($failure)->toBeInstanceOf(ConfigSectionException::class)
            ->and($failure->getSuggestion())
            ->toContain('a getter the replacement overrides is not called')
            ->toContain('constructor of its own');
    });

    it('does not check a class the container already holds an object for', function (): void {
        $project = configSectionBootProject(
            ['shop' => ['ShopSection' => configSectionBootClass('shop', 'ShopSection')]],
        );
        $class = $project['namespace'] . '\Shop\ShopSection';

        $app = configSectionBootLive(
            $project['base'],
            fn (ContainerInterface $container) => $container->instance($class, new $class('supplied')),
        );

        expect($app->container->get($class)->host)->toBe('supplied')
            ->and($app->container->resolvedInstances())->not->toHaveKey(ConfigRepositoryInterface::class);
    });

    it(
        'hydrates from the cached config on a boot from the discovery cache without checking again',
        function (): void {
            $project = configSectionBootProject(
                ['shop' => ['ShopSection' => configSectionBootClass('shop', 'ShopSection')]],
                ['shop' => ['host' => 'localhost']],
            );
            TestConsole::forApplication(configSectionBootLive($project['base']))
                ->run('discovery:cache')
                ->assertSuccessful();

            $cached = configSectionBootApplication($project['base']);
            $cached->initialize();
            $isCached = $cached->container->get(CachedDiscovery::class)->isCached();
            $resolvedAtBoot = $cached->container->resolvedInstances();

            expect($isCached)->toBeTrue()
                ->and($resolvedAtBoot)->not->toHaveKey(ConfigRepositoryInterface::class)
                ->and($cached->container->get($project['namespace'] . '\Shop\ShopSection')->host)->toBe('localhost');
        },
    );
});
