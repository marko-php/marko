<?php

declare(strict_types=1);

namespace Marko\Tests\PackageApps;

use Closure;
use Marko\Config\ConfigRepositoryInterface;
use Marko\Core\Application;
use Marko\Core\Discovery\CachedDiscovery;
use Marko\Core\Environment\AppEnvironment;
use Marko\Core\Module\ModuleManifest;
use PHPUnit\Framework\Assert;
use Random\RandomException;
use RuntimeException;
use Throwable;

/**
 * Boots a real application with one package linked into a temporary project,
 * runs one of the three checks of the package-apps suite on it, and puts the
 * process back as it was.
 *
 * What the suite is for: a package whose own tests pass can still be unusable
 * once installed, because its module.php binds something nobody provides, two
 * modules bind the same interface, a module needs another module it does not
 * require, or the cached boot differs from the live one. The checks find these
 * by running the real Application::boot() against the real module wiring:
 *
 * 1. bootsAlone(): the package and its Composer requirements, nothing else.
 * 2. uses(): the package with the packages its docs say to install next to it,
 *    then the main thing it does.
 * 3. usesFromCache(): the same from the discovery cache of a second boot.
 *
 * Known limit: the temporary apps borrow the repository's autoloader, so a
 * class from a package that is not linked can still be loaded. The suite finds
 * a missing module, not every missing Composer requirement.
 */
class PackageApp
{
    /** @var list<Application> */
    private array $apps = [];

    private string $project = '';

    /**
     * @param list<string> $packages Package names without the marko/ prefix, to link with their requirements
     */
    private function __construct(
        private readonly string $package,
        private readonly array $packages,
    ) {}

    /**
     * @throws Throwable
     */
    public static function bootsAlone(
        string $package,
        PackageCase $case,
    ): void {
        new self($package, [$package])->run($case, [], function (self $run) use ($package): void {
            $modules = array_map(fn (ModuleManifest $module): string => $module->name, $run->boot()->modules);

            Assert::assertContains(
                "marko/$package",
                $modules,
                "marko/$package booted alone, but it is not one of the app's modules: " . implode(', ', $modules),
            );
        });
    }

    /**
     * @throws Throwable
     */
    public static function uses(
        string $package,
        PackageCase $case,
    ): void {
        self::withCompanions($package, $case)->run($case, $case->files, function (self $run) use ($case): void {
            ($case->use)($run->boot());
        });
    }

    /**
     * @throws Throwable
     */
    public static function usesFromCache(
        string $package,
        PackageCase $case,
    ): void {
        self::withCompanions($package, $case)->run($case, $case->files, function (self $run) use ($case): void {
            $result = runIntegrationCommand($run->boot(), 'discovery:cache');

            Assert::assertSame(0, $result['exitCode'], "discovery:cache failed:\n" . $result['output']);

            $run->shutdownApps();
            $app = $run->boot();

            Assert::assertTrue(
                $app->container->get(CachedDiscovery::class)->isCached(),
                'The second boot did not use the discovery cache',
            );

            // The cached config is read on first use, and that read fails when APP_ENV is
            // not the one the cache was built in. Read it now, before a case can change it.
            $app->container->get(ConfigRepositoryInterface::class);

            ($case->use)($app);
        });
    }

    /**
     * The package, what its case installs next to it, and core, cli and routing.
     *
     * Those three are always linked because the temporary apps borrow the
     * repository's autoloader: Application finds RoutingBootstrapper there even
     * when the routing module is not linked, and a discovery cache built without
     * that module has no `routes` section, so the second boot would throw.
     */
    private static function withCompanions(
        string $package,
        PackageCase $case,
    ): self {
        return new self($package, [$package, ...$case->with, 'core', 'cli', 'routing']);
    }

    /**
     * @param array<string, string> $files Project-relative path => contents
     * @param Closure(self): void $check
     * @throws Throwable
     */
    private function run(
        PackageCase $case,
        array $files,
        Closure $check,
    ): void {
        $state = self::remember();

        // A case that closes one buffer closes this one, not the test runner's
        ob_start();

        $failure = null;

        try {
            self::applyEnvironment($case->env);
            self::assertNotDevelopment();

            $this->project = $this->createProject();

            foreach ($files as $path => $contents) {
                makeIntegrationDirectory(dirname("$this->project/$path"));
                file_put_contents("$this->project/$path", $contents);
            }

            // devai:install and storage:link write to getcwd()
            chdir($this->project);

            $check($this);
        } catch (Throwable $thrown) {
            $failure = $thrown;
        }

        // The failure of the case itself is the one to report, so a failed cleanup never hides it
        $cleanupFailure = $this->cleanUp($state);

        if ($failure !== null) {
            throw $failure;
        }

        if ($cleanupFailure !== null) {
            throw $cleanupFailure;
        }
    }

    /**
     * Fixture packages are linked by their directory, the others by name.
     *
     * @throws RandomException|RuntimeException
     */
    private function createProject(): string
    {
        $linked = self::resolve($this->packages, "the case for marko/$this->package");
        $fixtures = array_filter(
            $linked,
            fn (string $directory): bool => str_starts_with($directory, self::fixturesDirectory() . '/'),
        );

        return createIntegrationProject(
            array_keys(array_diff_key($linked, $fixtures)),
            $fixtures,
        );
    }

    private static function fixturesDirectory(): string
    {
        return dirname(__DIR__) . '/Fixtures';
    }

    /**
     * Shut every app down, put the process back as it was and remove the
     * project. A failing shutdown does not skip the rest.
     *
     * @param array<string, mixed> $state
     */
    private function cleanUp(
        array $state,
    ): ?Throwable {
        $failure = null;

        foreach ($this->apps as $app) {
            try {
                $app->shutdown();
            } catch (Throwable $thrown) {
                $failure ??= $thrown;
            }
        }

        try {
            self::restore($state);
        } finally {
            if ($this->project !== '') {
                removeIntegrationProject($this->project);
            }
        }

        return $failure;
    }

    /**
     * @return array<string, mixed>
     */
    private static function remember(): array
    {
        return [
            'env' => $_ENV,
            'process' => getenv(),
            'server' => $_SERVER,
            'get' => $_GET,
            'post' => $_POST,
            'cookie' => $_COOKIE,
            'hadSession' => isset($_SESSION),
            'session' => $_SESSION ?? null,
            'errorHandler' => get_error_handler(),
            'exceptionHandler' => get_exception_handler(),
            'displayErrors' => ini_get('display_errors'),
            'autoloaders' => spl_autoload_functions(),
            'workingDirectory' => getcwd(),
            'bufferLevel' => ob_get_level(),
        ];
    }

    /**
     * @param array<string, mixed> $state
     */
    private static function restore(
        array $state,
    ): void {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_abort();
        }

        self::restoreHandlers($state['errorHandler'], $state['exceptionHandler']);

        foreach (spl_autoload_functions() as $autoloader) {
            if (!in_array($autoloader, $state['autoloaders'], true)) {
                spl_autoload_unregister($autoloader);
            }
        }

        self::closeBuffersAbove($state['bufferLevel']);

        if ($state['displayErrors'] !== false) {
            ini_set('display_errors', $state['displayErrors']);
        }

        chdir($state['workingDirectory']);
        self::restoreEnvironment($state['env'], $state['process']);
        $_SERVER = $state['server'];
        $_GET = $state['get'];
        $_POST = $state['post'];
        $_COOKIE = $state['cookie'];

        if ($state['hadSession']) {
            $_SESSION = $state['session'];
        } else {
            unset($_SESSION);
        }
    }

    /**
     * Set directly, not through a .env file: EnvLoader never overrides a
     * variable that is already set, so a developer's exported REDIS_HOST
     * would win over the case.
     *
     * @param array<string, string> $variables
     */
    private static function applyEnvironment(
        array $variables,
    ): void {
        foreach (['MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $name) {
            unset($_ENV[$name]);
            putenv($name);
        }

        foreach (['APP_ENV' => 'testing', ...$variables] as $name => $value) {
            $_ENV[$name] = $value;
            putenv("$name=$value");
        }
    }

    /**
     * The discovery cache is skipped in development, so the cached check
     * would prove nothing.
     *
     * @throws RuntimeException
     */
    private static function assertNotDevelopment(): void
    {
        if (new AppEnvironment()->isDevelopment()) {
            throw new RuntimeException(
                'The env of a case selects a development environment, where the discovery cache is skipped. '
                . 'Leave APP_ENV and MARKO_ENV out of env and use withIntegrationAppEnv() inside use() '
                . 'for the part of the case that needs another environment.',
            );
        }
    }

    /**
     * @param array<string, mixed> $env
     * @param array<string, string> $process
     */
    private static function restoreEnvironment(
        array $env,
        array $process,
    ): void {
        $_ENV = $env;

        foreach (array_keys(getenv()) as $name) {
            if (!array_key_exists($name, $process)) {
                putenv((string) $name);
            }
        }

        foreach ($process as $name => $value) {
            if (getenv((string) $name) !== $value) {
                putenv("$name=$value");
            }
        }
    }

    private static function closeBuffersAbove(
        int $level,
    ): void {
        while (ob_get_level() > $level) {
            ob_end_clean();
        }
    }

    /**
     * @throws Throwable
     */
    private function shutdownApps(): void
    {
        foreach ($this->apps as $app) {
            $app->shutdown();
        }
    }

    /**
     * @throws Throwable
     */
    private function boot(): Application
    {
        return $this->apps[] = Application::boot($this->project);
    }

    private static function restoreHandlers(
        ?callable $errorHandler,
        ?callable $exceptionHandler,
    ): void {
        while (get_error_handler() !== $errorHandler) {
            if (get_error_handler() === null) {
                set_error_handler($errorHandler);

                break;
            }

            restore_error_handler();
        }

        while (get_exception_handler() !== $exceptionHandler) {
            if (get_exception_handler() === null) {
                set_exception_handler($exceptionHandler);

                break;
            }

            restore_exception_handler();
        }
    }

    /**
     * @param list<string> $packages
     * @return array<string, string> Package name => directory
     * @throws RuntimeException
     */
    private static function resolve(
        array $packages,
        string $requiredBy,
    ): array {
        $resolved = [];
        $queue = array_map(fn (string $name): array => [$name, $requiredBy], $packages);

        while ($queue !== []) {
            [$name, $requirer] = array_shift($queue);

            if (isset($resolved[$name])) {
                continue;
            }

            $directory = array_find(
                [self::fixturesDirectory() . "/$name", dirname(__DIR__, 3) . "/packages/$name"],
                is_dir(?),
            ) ?? throw new RuntimeException(
                "marko/$name is required by $requirer, but there is no tests/PackageApps/Fixtures/$name and no packages/$name.",
            );
            $resolved[$name] = $directory;
            $composer = json_decode((string) file_get_contents("$directory/composer.json"), true);

            foreach (array_keys($composer['require'] ?? []) as $required) {
                if (str_starts_with($required, 'marko/')) {
                    $queue[] = [substr($required, 6), "marko/$name"];
                }
            }
        }

        return $resolved;
    }
}
