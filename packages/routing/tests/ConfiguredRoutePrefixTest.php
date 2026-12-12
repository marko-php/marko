<?php

declare(strict_types=1);

use Marko\Config\ConfigRepositoryInterface;
use Marko\Config\Exceptions\ConfigCacheException;
use Marko\Config\Exceptions\ConfigException;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Core\Application;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\Core\Discovery\CachedDiscovery;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\RoutePrefix;
use Marko\Routing\Exceptions\RouteConflictException;
use Marko\Routing\Exceptions\RouteException;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;
use Marko\Routing\RouteCollection;
use Marko\Routing\RouteDefinition;
use Marko\Routing\RouteDiscovery;
use Marko\Routing\UrlGeneratorInterface;

/**
 * @noinspection PhpUnused - Actions are discovered via route attributes
 */
#[RoutePrefix(config: 'admin.route_prefix')]
class ConfiguredPrefixUnwiredController
{
    #[Get('/login')]
    public function login(): Response
    {
        return new Response('login page');
    }
}

/**
 * Build a project whose vendor/marko/{core,routing,config} link to this
 * monorepo and whose app/shop module declares controllers in a namespace
 * unique to this test.
 *
 * @param array<string, string> $classes Class name => source after the shared header (namespace and imports)
 * @param string|null $configBody PHP source of the config file, or null for a file that sets 'shop.route_prefix' to '/admin'
 * @param bool $configInModule Put the config file in app/shop/config instead of the project's config directory
 * @return array{base: string, namespace: string}
 */
function configuredPrefixProject(
    array $classes = [],
    ?string $configBody = null,
    bool $configInModule = false,
): array {
    $root = dirname(__DIR__, 3);
    $id = bin2hex(random_bytes(6));
    $namespace = "ConfiguredPrefix$id";
    $base = sys_get_temp_dir() . "/marko-configured-prefix-$id";
    $src = "$base/app/shop/src";
    $configDirectory = $configInModule ? "$base/app/shop/config" : "$base/config";

    mkdir("$base/vendor/marko", 0755, true);
    mkdir($src, 0755, true);
    mkdir($configDirectory, 0755, true);
    symlink("$root/packages/core", "$base/vendor/marko/core");
    symlink("$root/packages/routing", "$base/vendor/marko/routing");
    symlink("$root/packages/config", "$base/vendor/marko/config");

    file_put_contents("$base/app/shop/composer.json", json_encode([
        'name' => 'app/shop',
        'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
        'extra' => ['marko' => ['module' => true]],
    ]));
    file_put_contents(
        "$configDirectory/shop.php",
        $configBody ?? "<?php\n\nreturn ['route_prefix' => '/admin'];\n",
    );

    $header = "<?php\n\ndeclare(strict_types=1);\n\nnamespace $namespace;\n\n"
        . "use Marko\\Core\\Attributes\\Preference;\nuse Marko\\Routing\\Attributes\\DisableRoute;\n"
        . "use Marko\\Routing\\Attributes\\Get;\nuse Marko\\Routing\\Attributes\\RoutePrefix;\n"
        . "use Marko\\Routing\\Http\\Response;\n\n";

    $classes = $classes === [] ? ['LoginController' => configuredPrefixLoginController()] : $classes;

    foreach ($classes as $name => $source) {
        file_put_contents("$src/$name.php", $header . $source);
    }

    return ['base' => $base, 'namespace' => $namespace];
}

function configuredPrefixConfigFile(
    string $value,
): string {
    return "<?php\n\nreturn ['route_prefix' => " . var_export($value, true) . "];\n";
}

function configuredPrefixLoginController(
    string $attribute = "#[RoutePrefix(config: 'shop.route_prefix')]",
): string {
    return <<<PHP
        $attribute
        class LoginController
        {
            #[Get('/login', name: 'login')]
            public function login(): Response { return new Response('login page'); }
        }
        PHP;
}

/**
 * Delete a project built by configuredPrefixProject(). Symlinks are unlinked, never followed.
 */
function configuredPrefixCleanup(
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
            configuredPrefixCleanup("$path/$item");
        }
    }

    rmdir($path);
}

function configuredPrefixApplication(
    string $base,
): Application {
    return new Application(
        vendorPath: "$base/vendor",
        modulesPath: "$base/modules",
        appPath: "$base/app",
    );
}

function configuredPrefixRequest(
    string $method,
    string $uri,
): Request {
    return new Request(server: ['REQUEST_METHOD' => $method, 'REQUEST_URI' => $uri]);
}

/**
 * Boot a live app for the project and return the paths of its routes.
 *
 * @return array<int, string>
 */
function configuredPrefixPaths(
    string $base,
): array {
    $app = configuredPrefixApplication($base);
    $app->initialize(false);

    return array_map(
        fn (RouteDefinition $route): string => $route->path,
        $app->container->get(RouteCollection::class)->all(),
    );
}

/**
 * Boot a live app for the project and return the exception the boot throws.
 */
function configuredPrefixBootFailure(
    string $base,
): Throwable {
    $app = configuredPrefixApplication($base);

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

/**
 * Boot a live app for the project and compile the discovery cache with the real discovery:cache command.
 */
function configuredPrefixCompile(
    string $base,
): void {
    $app = configuredPrefixApplication($base);
    $app->initialize(false);
    $result = configuredPrefixRunCommand($app, 'discovery:cache');

    if ($result['exitCode'] !== 0) {
        throw new RuntimeException("discovery:cache failed:\n" . $result['output']);
    }
}

/**
 * @return array{exitCode: int, output: string}
 */
function configuredPrefixRunCommand(
    Application $app,
    string $command,
): array {
    $stream = fopen('php://memory', 'w+');
    $exitCode = $app->commandRunner->run($command, new Input(['marko', $command]), new Output($stream));
    rewind($stream);
    $output = (string) stream_get_contents($stream);
    fclose($stream);

    return ['exitCode' => $exitCode, 'output' => $output];
}

describe('configured route prefix', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
            $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
            unset($_ENV[$key]);
            putenv($key);
        }

        $_ENV['APP_ENV'] = 'production';
        $this->base = null;
        $this->extraBases = [];
    });

    afterEach(function (): void {
        foreach ($this->savedEnv as $key => [$env, $process]) {
            unset($_ENV[$key]);
            putenv($key);

            if ($env !== null) {
                $_ENV[$key] = $env;
            }

            if ($process !== false) {
                putenv("$key=$process");
            }
        }

        foreach ([$this->base, ...$this->extraBases] as $base) {
            if ($base !== null) {
                configuredPrefixCleanup($base);
            }
        }
    });

    it('prefixes routes with the value of the configured key', function (): void {
        $project = configuredPrefixProject();
        $this->base = $project['base'];
        $app = configuredPrefixApplication($project['base']);
        $app->initialize(false);

        $list = configuredPrefixRunCommand($app, 'route:list');

        expect($app->router->handle(configuredPrefixRequest('GET', '/admin/login'))->body())->toBe('login page')
            ->and($list['exitCode'])->toBe(0)
            ->and($list['output'])->toContain('/admin/login');
    });

    it('puts the config value before the literal prefix when both are given', function (): void {
        $project = configuredPrefixProject([
            'LoginController' => configuredPrefixLoginController(
                "#[RoutePrefix('/api/v1', config: 'shop.route_prefix')]",
            ),
        ]);
        $this->base = $project['base'];

        expect(configuredPrefixPaths($project['base']))->toBe(['/admin/api/v1/login']);
    });

    it('trims a trailing slash from the configured prefix', function (
        string $configured,
        string $literal,
        string $expected,
    ): void {
        $project = configuredPrefixProject(
            [
                'LoginController' => configuredPrefixLoginController(
                    "#[RoutePrefix('$literal', config: 'shop.route_prefix')]",
                ),
            ],
            configuredPrefixConfigFile($configured),
        );
        $this->base = $project['base'];

        expect(configuredPrefixPaths($project['base']))->toBe([$expected]);
    })->with([
        'trailing slash' => ['/admin/', '', '/admin/login'],
        'slash alone' => ['/', '', '/login'],
        'slash alone with a literal prefix' => ['/', '/api', '/api/login'],
    ]);

    it(
        'throws when the configured prefix does not start with a slash, naming the key and the controller',
        function (string $configured): void {
            $project = configuredPrefixProject(configBody: configuredPrefixConfigFile($configured));
            $this->base = $project['base'];

            /** @var RouteException $exception */
            $exception = configuredPrefixBootFailure($project['base']);

            expect($exception)->toBeInstanceOf(RouteException::class)
                ->and($exception->getMessage())->toContain('shop.route_prefix')
                ->toContain("'$configured'")
                ->and($exception->getContext())->toContain($project['namespace'] . '\LoginController')
                ->and($exception->getSuggestion())->not->toBeEmpty();
        },
    )->with([
        'no leading slash' => ['admin'],
        'empty string' => [''],
    ]);

    it('throws when the configured prefix contains a route parameter', function (string $configured): void {
        $project = configuredPrefixProject(configBody: configuredPrefixConfigFile($configured));
        $this->base = $project['base'];

        /** @var RouteException $exception */
        $exception = configuredPrefixBootFailure($project['base']);

        expect($exception)->toBeInstanceOf(RouteException::class)
            ->and($exception->getMessage())->toContain('shop.route_prefix')
            ->toContain("'$configured'")
            ->toContain('parameter')
            ->and($exception->getContext())->toContain($project['namespace'] . '\LoginController')
            ->and($exception->getSuggestion())->not->toBeEmpty();
    })->with([
        'a parameter' => ['/admin/{id}'],
        'an opening brace' => ['/admin/{'],
        'a closing brace' => ['/admin/}'],
    ]);

    it('throws when the configured prefix contains a character that route() refuses', function (
        string $configured,
    ): void {
        $project = configuredPrefixProject(configBody: configuredPrefixConfigFile($configured));
        $this->base = $project['base'];

        /** @var RouteException $exception */
        $exception = configuredPrefixBootFailure($project['base']);

        expect($exception)->toBeInstanceOf(RouteException::class)
            ->and($exception->getMessage())->toContain('shop.route_prefix')
            ->toContain("'$configured'")
            ->and($exception->getContext())->toContain($project['namespace'] . '\LoginController')
            ->and($exception->getSuggestion())->not->toBeEmpty();
    })->with([
        'a leading double slash' => ['//admin'],
        'a double slash alone' => ['//'],
        'a space' => ['/a b'],
        'a non-ASCII character' => ['/café'],
        'a question mark' => ['/a?b'],
        'a hash' => ['/a#b'],
        'a caret' => ['/a^b'],
        'a double quote' => ['/a"b'],
        'an angle bracket' => ['/a<b'],
        'a backslash' => ['/a\\b'],
        'a newline' => ["/a\nb"],
        'a NUL byte' => ["/a\0b"],
    ]);

    it('accepts a configured prefix with characters that route() allows', function (
        string $configured,
        string $expected,
    ): void {
        $project = configuredPrefixProject(configBody: configuredPrefixConfigFile($configured));
        $this->base = $project['base'];

        expect(configuredPrefixPaths($project['base']))->toBe([$expected]);
    })->with([
        'a plain path' => ['/admin', '/admin/login'],
        'a trailing slash' => ['/admin/', '/admin/login'],
        'a percent-encoded character' => ['/caf%C3%A9', '/caf%C3%A9/login'],
        'a pipe' => ['/a|b', '/a|b/login'],
        'square brackets' => ['/a[b]', '/a[b]/login'],
        'a stray percent sign' => ['/a%zz', '/a%zz/login'],
    ]);

    it('throws when the config key does not exist', function (
        string $configBody,
        string $exceptionClass,
    ): void {
        $project = configuredPrefixProject(configBody: $configBody);
        $this->base = $project['base'];

        $exception = configuredPrefixBootFailure($project['base']);

        expect($exception)->toBeInstanceOf($exceptionClass)
            ->and($exception->getMessage())->toContain('shop.route_prefix');
    })->with([
        'a missing key' => ["<?php\n\nreturn ['other' => '/x'];\n", ConfigNotFoundException::class],
        'a null value' => ["<?php\n\nreturn ['route_prefix' => null];\n", ConfigException::class],
        'an array value' => ["<?php\n\nreturn ['route_prefix' => ['/a']];\n", ConfigException::class],
    ]);

    it('throws when the attribute has neither a prefix nor a config key', function (string $attribute): void {
        $project = configuredPrefixProject(['LoginController' => configuredPrefixLoginController($attribute)]);
        $this->base = $project['base'];

        /** @var RouteException $exception */
        $exception = configuredPrefixBootFailure($project['base']);

        expect($exception)->toBeInstanceOf(RouteException::class)
            ->and($exception->getMessage())->toContain('config')
            ->and($exception->getContext())->toContain($project['namespace'] . '\LoginController')
            ->and($exception->getSuggestion())->not->toBeEmpty();
    })->with([
        'no arguments' => ['#[RoutePrefix]'],
        'only a name prefix' => ["#[RoutePrefix(namePrefix: 'x.')]"],
    ]);

    it('throws when a configured prefix is used without a container', function (): void {
        $discovery = new RouteDiscovery();

        expect(fn () => $discovery->discoverFromClass(ConfiguredPrefixUnwiredController::class))
            ->toThrow(RouteException::class, 'admin.route_prefix');
    });

    it(
        'does not resolve the config repository when no controller uses a configured prefix',
        function (): void {
            $plain = configuredPrefixProject([
                'LoginController' => configuredPrefixLoginController("#[RoutePrefix('/account')]"),
            ]);
            $configured = configuredPrefixProject();
            $this->base = $plain['base'];
            $this->extraBases[] = $configured['base'];

            $plainApp = configuredPrefixApplication($plain['base']);
            $plainApp->initialize(false);
            $configuredApp = configuredPrefixApplication($configured['base']);
            $configuredApp->initialize(false);

            expect($plainApp->router->handle(configuredPrefixRequest('GET', '/account/login'))->body())
                ->toBe('login page')
                ->and($plainApp->container->resolvedInstances())->not->toHaveKey(ConfigRepositoryInterface::class)
                ->and($configuredApp->container->resolvedInstances())->toHaveKey(ConfigRepositoryInterface::class);
        },
    );

    it('stores the resolved path in the discovery cache and serves it on a cached boot', function (): void {
        $project = configuredPrefixProject();
        $this->base = $project['base'];
        configuredPrefixCompile($project['base']);

        $cached = configuredPrefixApplication($project['base']);
        $cached->initialize();

        expect($cached->container->get(CachedDiscovery::class)->isCached())->toBeTrue()
            ->and($cached->container->resolvedInstances())->not->toHaveKey(ConfigRepositoryInterface::class)
            ->and($cached->router->handle(configuredPrefixRequest('GET', '/admin/login'))->body())
            ->toBe('login page');
    });

    it(
        'keeps the routes and the config value in step when the config file changes after caching',
        function (): void {
            $project = configuredPrefixProject(configInModule: true);
            $this->base = $project['base'];
            $configFile = "{$project['base']}/app/shop/config/shop.php";
            configuredPrefixCompile($project['base']);

            file_put_contents($configFile, configuredPrefixConfigFile('/backoffice'));

            $stale = configuredPrefixApplication($project['base']);
            $stale->initialize();

            expect($stale->container->get(CachedDiscovery::class)->isCached())->toBeTrue()
                ->and($stale->router->handle(configuredPrefixRequest('GET', '/admin/login'))->body())
                ->toBe('login page')
                ->and($stale->container->get(ConfigRepositoryInterface::class)->getString('shop.route_prefix'))
                ->toBe('/admin');

            configuredPrefixCompile($project['base']);

            $fresh = configuredPrefixApplication($project['base']);
            $fresh->initialize();

            expect($fresh->container->get(CachedDiscovery::class)->isCached())->toBeTrue()
                ->and($fresh->router->handle(configuredPrefixRequest('GET', '/backoffice/login'))->body())
                ->toBe('login page')
                ->and($fresh->container->get(ConfigRepositoryInterface::class)->getString('shop.route_prefix'))
                ->toBe('/backoffice');
        },
    );

    it(
        'throws from the config repository when the environment variable behind the prefix changed after caching',
        function (): void {
            $variable = 'MARKO_TEST_ROUTE_PREFIX_' . strtoupper(bin2hex(random_bytes(4)));
            $this->savedEnv[$variable] = [null, false];
            $_ENV[$variable] = '/admin';
            putenv("$variable=/admin");

            $project = configuredPrefixProject(
                configBody: "<?php\n\nuse Marko\\Config\\Env;\n\nreturn ['route_prefix' => Env::string('$variable', '/')];\n",
            );
            $this->base = $project['base'];
            configuredPrefixCompile($project['base']);

            $_ENV[$variable] = '/backoffice';
            putenv("$variable=/backoffice");

            $cached = configuredPrefixApplication($project['base']);
            $cached->initialize();
            $resolve = fn () => $cached->container->get(ConfigRepositoryInterface::class);

            expect($resolve)->toThrow(ConfigCacheException::class, $variable);
        },
    );

    it('generates URLs for a named route under the configured prefix', function (): void {
        $project = configuredPrefixProject([
            'LoginController' => configuredPrefixLoginController(
                "#[RoutePrefix(namePrefix: 'auth.', config: 'shop.route_prefix')]",
            ),
        ]);
        $this->base = $project['base'];
        $app = configuredPrefixApplication($project['base']);
        $app->initialize(false);

        expect($app->container->get(UrlGeneratorInterface::class)->route('auth.login'))->toBe('/admin/login');
    });

    it('throws a RouteConflictException when a configured prefix makes two routes equal', function (): void {
        $project = configuredPrefixProject([
            'LoginController' => configuredPrefixLoginController(),
            'AdminLoginController' => <<<'PHP'
                #[RoutePrefix('/admin')]
                class AdminLoginController
                {
                    #[Get('/login')]
                    public function login(): Response { return new Response('literal login page'); }
                }
                PHP,
        ]);
        $this->base = $project['base'];

        expect(configuredPrefixBootFailure($project['base']))->toBeInstanceOf(RouteConflictException::class);
    });

    it('keeps the leading slash rule for a literal prefix that is combined with a config key', function (): void {
        $project = configuredPrefixProject([
            'LoginController' => configuredPrefixLoginController(
                "#[RoutePrefix('api', config: 'shop.route_prefix')]",
            ),
        ]);
        $this->base = $project['base'];

        $exception = configuredPrefixBootFailure($project['base']);

        expect($exception)->toBeInstanceOf(RouteException::class)
            ->and($exception->getMessage())->toBe("Route prefix 'api' must start with '/'");
    });

    it("keeps the parent's configured prefix on a Preference subclass", function (): void {
        $project = configuredPrefixProject([
            'BaseController' => <<<'PHP'
                #[RoutePrefix(config: 'shop.route_prefix')]
                class BaseController
                {
                    #[Get('/dashboard')]
                    public function dashboard(): Response { return new Response('base dashboard'); }

                    #[Get('/settings')]
                    public function settings(): Response { return new Response('base settings'); }
                }
                PHP,
            'PreferredController' => <<<'PHP'
                #[Preference(replaces: BaseController::class)]
                class PreferredController extends BaseController
                {
                    #[Get('/settings')]
                    public function settings(): Response { return new Response('preferred settings'); }
                }
                PHP,
        ]);
        $this->base = $project['base'];
        $app = configuredPrefixApplication($project['base']);
        $app->initialize(false);
        $paths = array_map(
            fn (RouteDefinition $route): string => "$route->path => $route->controller::$route->action",
            $app->container->get(RouteCollection::class)->all(),
        );
        sort($paths);
        $namespace = $project['namespace'];

        expect($paths)->toBe([
            "/admin/dashboard => $namespace\\PreferredController::dashboard",
            "/admin/settings => $namespace\\PreferredController::settings",
        ])->and($app->router->handle(configuredPrefixRequest('GET', '/admin/settings'))->body())
            ->toBe('preferred settings');
    });
});
