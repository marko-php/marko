<?php

declare(strict_types=1);

namespace Marko\ErrorsAdvanced\Tests\Feature;

use Closure;
use Marko\Core\Application;
use Marko\Core\Module\ModuleManifest;
use Marko\Errors\Contracts\ErrorHandlerInterface;
use Marko\ErrorsAdvanced\AdvancedErrorHandler;
use Marko\ErrorsSimple\SimpleErrorHandler;
use ReflectionFunction;
use ReflectionProperty;

/**
 * Build a project whose vendor/marko/* link to this monorepo, with an app module holding the
 * given classes (one class per file), so the real module.php files run.
 *
 * @param array<string, string> $classes Class name => class body
 * @param string|null $moduleFile Source of the app module.php; {namespace} is replaced with the app namespace
 * @param array<string, string> $require Composer requirements of the app module
 * @return array{base: string, namespace: string}
 */
function errorsAdvancedBootProject(
    array $classes = [],
    ?string $moduleFile = null,
    array $require = [],
): array {
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-errors-advanced-boot-' . bin2hex(random_bytes(6));
    $namespace = 'ErrorsAdvancedBoot' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/app/shop/src", 0755, true);

    foreach (['core', 'clock', 'errors', 'errors-simple', 'errors-advanced'] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    $composer = [
        'name' => 'app/shop',
        'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
        'extra' => ['marko' => ['module' => true]],
    ];

    if ($require !== []) {
        $composer['require'] = $require;
    }

    file_put_contents("$base/app/shop/composer.json", json_encode($composer, JSON_THROW_ON_ERROR));

    foreach ($classes as $name => $body) {
        file_put_contents(
            "$base/app/shop/src/$name.php",
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace $namespace;\n\n$body\n",
        );
    }

    if ($moduleFile !== null) {
        file_put_contents("$base/app/shop/module.php", str_replace('{namespace}', $namespace, $moduleFile));
    }

    return ['base' => $base, 'namespace' => $namespace];
}

/**
 * Delete a project built by errorsAdvancedBootProject(). Symlinks are unlinked, never followed.
 */
function errorsAdvancedBootCleanup(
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
            errorsAdvancedBootCleanup("$path/$item");
        }
    }

    rmdir($path);
}

/**
 * An app class that implements ErrorHandlerInterface and does nothing.
 */
function errorsAdvancedBootNullHandler(
    string $name,
    string $attribute = '',
): string {
    return <<<PHP
        use Marko\\Core\\Attributes\\Preference;
        use Marko\\Errors\\Contracts\\ErrorHandlerInterface;
        use Marko\\Errors\\ErrorReport;
        use Marko\\ErrorsSimple\\SimpleErrorHandler;
        use Throwable;

        $attribute
        class $name implements ErrorHandlerInterface
        {
            public function __construct(
                public SimpleErrorHandler \$fallback,
            ) {}

            public function handle(ErrorReport \$report): void {}

            public function handleException(Throwable \$exception): void {}

            public function handleError(
                int \$level,
                string \$message,
                string \$file,
                int \$line,
            ): bool {
                return false;
            }

            public function register(): void {}

            public function unregister(): void {}
        }
        PHP;
}

/**
 * Run a script that boots the project and throws, in its own process, and return its output.
 */
function errorsAdvancedBootUncaught(
    string $base,
    string $appEnv,
): string {
    $root = dirname(__DIR__, 4);
    $script = "$base/uncaught.php";

    file_put_contents($script, <<<PHP
        <?php

        declare(strict_types=1);

        require '$root/vendor/autoload.php';

        Marko\\Core\\Application::boot(__DIR__);

        throw new RuntimeException('secret detail');
        PHP);

    $environment = array_filter(
        getenv(),
        fn (string $name): bool => !in_array(
            $name,
            ['MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH', 'PARATEST', 'TEST_TOKEN', 'UNIQUE_TEST_TOKEN'],
            true,
        )
            && !str_starts_with($name, 'PEST_PARALLEL'),
        ARRAY_FILTER_USE_KEY,
    );
    $environment['APP_ENV'] = $appEnv;

    $stdout = "$base/stdout.txt";
    $stderr = "$base/stderr.txt";
    $process = proc_open(
        [PHP_BINARY, $script],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', $stdout, 'w'], 2 => ['file', $stderr, 'w']],
        $pipes,
        $base,
        $environment,
    );
    proc_close($process);

    return file_get_contents($stdout) . file_get_contents($stderr);
}

describe('errors-advanced boot', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
            $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
            unset($_ENV[$key]);
            putenv($key);
        }

        $this->base = null;
        $this->app = null;
    });

    afterEach(function (): void {
        $this->app?->shutdown();

        if ($this->base !== null) {
            errorsAdvancedBootCleanup($this->base);
        }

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
    });

    it('boots an app with errors-advanced and errors-simple installed', function (): void {
        $this->base = errorsAdvancedBootProject()['base'];
        $this->app = Application::boot($this->base);

        $names = array_map(fn (ModuleManifest $module): string => $module->name, $this->app->modules);

        expect($names)->toContain('marko/errors-simple')
            ->toContain('marko/errors-advanced');
    });

    it('uses the advanced handler when errors-advanced is installed', function (): void {
        $this->base = errorsAdvancedBootProject()['base'];
        $this->app = Application::boot($this->base);

        $handler = $this->app->container->get(ErrorHandlerInterface::class);

        expect($handler)->toBeInstanceOf(AdvancedErrorHandler::class)
            ->and($this->app->container->get(ErrorHandlerInterface::class))->toBe($handler);
    });

    it('registers one error handler and one exception handler, and shutdown removes them', function (): void {
        $errorHandlerBefore = get_error_handler();
        $exceptionHandlerBefore = get_exception_handler();
        $this->base = errorsAdvancedBootProject()['base'];
        $this->app = Application::boot($this->base);
        $handler = $this->app->container->get(ErrorHandlerInterface::class);

        $errorHandler = get_error_handler();
        $exceptionHandler = get_exception_handler();
        restore_error_handler();
        $errorHandlerBelow = get_error_handler();
        restore_exception_handler();
        $exceptionHandlerBelow = get_exception_handler();
        set_error_handler($errorHandler);
        set_exception_handler($exceptionHandler);

        $this->app->shutdown();

        expect($errorHandler)->toBe([$handler, 'handleError'])
            ->and($exceptionHandler)->toBeInstanceOf(Closure::class)
            ->and(new ReflectionFunction($exceptionHandler)->getClosureThis())->toBe($handler)
            ->and($errorHandlerBelow)->toBe($errorHandlerBefore)
            ->and($exceptionHandlerBelow)->toBe($exceptionHandlerBefore)
            ->and(get_error_handler())->toBe($errorHandlerBefore)
            ->and(get_exception_handler())->toBe($exceptionHandlerBefore);
    });

    it('lets an app module replace prettyHtmlFormatter with arguments', function (): void {
        $project = errorsAdvancedBootProject(
            [
                'AppFormatter' => <<<'PHP'
                    use Marko\Errors\Contracts\FormatterInterface;
                    use Marko\Errors\ErrorReport;

                    class AppFormatter implements FormatterInterface
                    {
                        public function format(
                            ErrorReport $report,
                        ): string {
                            return 'app page';
                        }
                    }
                    PHP,
            ],
            <<<'PHP'
                <?php

                declare(strict_types=1);

                use Marko\ErrorsAdvanced\AdvancedErrorHandler;

                return [
                    'arguments' => [
                        AdvancedErrorHandler::class => ['prettyHtmlFormatter' => {namespace}\AppFormatter::class],
                    ],
                ];
                PHP,
        );
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        $handler = $this->app->container->get(ErrorHandlerInterface::class);

        expect(new ReflectionProperty(AdvancedErrorHandler::class, 'prettyHtmlFormatter')->getValue($handler))
            ->toBeInstanceOf($project['namespace'] . '\AppFormatter');
    });

    it('lets an app module bind its own error handler over both packages', function (): void {
        $project = errorsAdvancedBootProject(
            ['AppErrorHandler' => errorsAdvancedBootNullHandler('AppErrorHandler')],
            <<<'PHP'
                <?php

                declare(strict_types=1);

                use Marko\Errors\Contracts\ErrorHandlerInterface;

                return [
                    'bindings' => [
                        ErrorHandlerInterface::class => {namespace}\AppErrorHandler::class,
                    ],
                ];
                PHP,
            ['marko/errors-advanced' => '*'],
        );
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        expect($this->app->container->get(ErrorHandlerInterface::class))
            ->toBeInstanceOf($project['namespace'] . '\AppErrorHandler');
    });

    it('keeps working when an app module binds AdvancedErrorHandler itself', function (): void {
        $errorHandlerBefore = get_error_handler();
        $exceptionHandlerBefore = get_exception_handler();
        $project = errorsAdvancedBootProject(
            moduleFile: <<<'PHP'
                <?php

                declare(strict_types=1);

                use Marko\Errors\Contracts\ErrorHandlerInterface;
                use Marko\ErrorsAdvanced\AdvancedErrorHandler;

                return [
                    'bindings' => [
                        ErrorHandlerInterface::class => AdvancedErrorHandler::class,
                    ],
                ];
                PHP,
        );
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        $handler = $this->app->container->get(ErrorHandlerInterface::class);
        $this->app->shutdown();

        expect($handler)->toBeInstanceOf(AdvancedErrorHandler::class)
            ->and(get_error_handler())->toBe($errorHandlerBefore)
            ->and(get_exception_handler())->toBe($exceptionHandlerBefore);
    });

    it('lets a Preference on ErrorHandlerInterface replace both handlers', function (): void {
        $project = errorsAdvancedBootProject([
            'PreferredErrorHandler' => errorsAdvancedBootNullHandler(
                'PreferredErrorHandler',
                '#[Preference(replaces: ErrorHandlerInterface::class)]',
            ),
        ]);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        $handler = $this->app->container->get(ErrorHandlerInterface::class);

        expect($handler)->toBeInstanceOf($project['namespace'] . '\PreferredErrorHandler')
            ->and($handler->fallback)->toBeInstanceOf(SimpleErrorHandler::class)
            ->not->toBeInstanceOf(AdvancedErrorHandler::class);
    });

    describe('page', function (): void {
        beforeEach(function (): void {
            $project = errorsAdvancedBootProject(
                moduleFile: <<<'PHP'
                    <?php

                    declare(strict_types=1);

                    use Marko\ErrorsSimple\Environment;

                    return [
                        'arguments' => [
                            Environment::class => ['sapi' => 'fpm-fcgi'],
                        ],
                    ];
                    PHP,
            );
            $this->base = $project['base'];
        });

        it('shows the detailed page in development', function (): void {
            $output = errorsAdvancedBootUncaught($this->base, 'local');

            expect(str_contains($output, 'secret detail'))->toBeTrue($output)
                ->and(str_contains($output, 'prefers-color-scheme: dark'))->toBeTrue($output);
        });

        it('shows the generic page in production', function (): void {
            $output = errorsAdvancedBootUncaught($this->base, 'production');

            expect(str_contains($output, 'An error occurred'))->toBeTrue($output)
                ->and(str_contains($output, 'prefers-color-scheme: dark'))->toBeTrue($output)
                ->and(str_contains($output, 'secret detail'))->toBeFalse($output)
                ->and(str_contains($output, "$this->base/uncaught.php"))->toBeFalse($output);
        });
    });
});
