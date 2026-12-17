<?php

declare(strict_types=1);

namespace Marko\Routing\Tests\Http\UnhandledExceptionHandlerBoot;

use Marko\Core\Application;
use Marko\Core\Module\ModuleManifest;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\UnhandledExceptionHandlerInterface;
use RuntimeException;

/**
 * Build a project whose vendor/marko/* link to this monorepo, with an app module
 * holding a controller that throws and reporters that write what they were given
 * to reports.log, so the real module.php files and the real router run.
 *
 * @param list<string>|null $reporters short names of the reporter classes for routing.error_reporters, written
 *        as a map from the lowercase name; null writes no key, [] writes an empty map
 * @param array<string, string> $classes more classes of the app module by short name; {ns} stands for the namespace
 * @param list<string> $globalMiddleware short names of classes in $classes to register as global middleware
 * @return array{base: string, namespace: string}
 */
function unhandledExceptionBootProject(
    ?array $reporters = null,
    array $classes = [],
    array $globalMiddleware = [],
): array {
    $root = dirname(__DIR__, 4);
    $id = bin2hex(random_bytes(6));
    $namespace = "UnhandledExceptionBoot$id";
    $base = sys_get_temp_dir() . "/marko-unhandled-exception-boot-$id";

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir("$base/app/shop/src", 0755, true);

    foreach (['core', 'routing', 'config', 'clock', 'errors'] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    $routingConfig = ['signing' => ['key' => str_repeat('k', 32)]];

    if ($reporters !== null) {
        $routingConfig['error_reporters'] = array_combine(
            array_map(strtolower(?), $reporters),
            array_map(static fn (string $name): string => "$namespace\\$name", $reporters),
        );
    }

    file_put_contents("$base/config/routing.php", '<?php return ' . var_export($routingConfig, true) . ';');

    file_put_contents("$base/app/shop/composer.json", json_encode([
        'name' => 'app/shop',
        'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
        'extra' => ['marko' => ['module' => true]],
    ], JSON_THROW_ON_ERROR));

    file_put_contents("$base/app/shop/src/ShopController.php", <<<PHP
        <?php

        declare(strict_types=1);

        namespace $namespace;

        use Marko\\Routing\\Attributes\\Get;
        use RuntimeException;

        class ShopController
        {
            #[Get('/boom')]
            public function boom(): never
            {
                throw new RuntimeException('boom');
            }
        }
        PHP);

    file_put_contents("$base/app/shop/src/RecordingReporter.php", <<<PHP
        <?php

        declare(strict_types=1);

        namespace $namespace;

        use Marko\\Errors\\Contracts\\ErrorReporterInterface;
        use Marko\\Errors\\ErrorReport;

        abstract class RecordingReporter implements ErrorReporterInterface
        {
            abstract protected function label(): string;

            public function report(
                ErrorReport \$report,
            ): void {
                file_put_contents(
                    dirname(__DIR__, 3) . '/reports.log',
                    json_encode([
                        \$this->label(),
                        \$report->throwable->getMessage(),
                        \$report->request?->method,
                        \$report->request?->path,
                        \$report->request?->route,
                    ]) . "\\n",
                    FILE_APPEND,
                );
            }

            public function shouldReport(
                ErrorReport \$report,
            ): bool {
                return true;
            }
        }
        PHP);

    foreach (['First', 'Second'] as $label) {
        file_put_contents("$base/app/shop/src/{$label}Reporter.php", <<<PHP
            <?php

            declare(strict_types=1);

            namespace $namespace;

            class {$label}Reporter extends RecordingReporter
            {
                protected function label(): string
                {
                    return '$label';
                }
            }
            PHP);
    }

    foreach ($classes as $name => $source) {
        file_put_contents("$base/app/shop/src/$name.php", str_replace('{ns}', $namespace, $source));
    }

    if ($globalMiddleware !== []) {
        file_put_contents(
            "$base/app/shop/module.php",
            '<?php return ' . var_export([
                'globalMiddleware' => array_map(
                    static fn (string $name): string => "$namespace\\$name",
                    $globalMiddleware,
                ),
            ], true) . ';',
        );
    }

    return ['base' => $base, 'namespace' => $namespace];
}

/**
 * Delete a project built by unhandledExceptionBootProject(). Symlinks are unlinked, never followed.
 */
function unhandledExceptionBootCleanup(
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
            unhandledExceptionBootCleanup("$path/$item");
        }
    }

    rmdir($path);
}

/**
 * A GET request as the web server hands it over, query string included in the URI.
 */
function unhandledExceptionBootRequest(
    string $uri,
): Request {
    return new Request(server: [
        'REQUEST_METHOD' => 'GET',
        'REQUEST_URI' => $uri,
        'REMOTE_ADDR' => '10.0.0.1',
        'HTTP_HOST' => 'shop.example',
    ]);
}

/**
 * What the reporters wrote, one decoded line each.
 *
 * @return list<array<int, string|null>>
 */
function unhandledExceptionBootReports(
    string $base,
): array {
    $file = "$base/reports.log";

    if (!is_file($file)) {
        return [];
    }

    return array_map(
        static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
        array_values(array_filter(explode("\n", (string) file_get_contents($file)))),
    );
}

/**
 * Add a vendor package that contributes one reporter, named "vendor", through its own config/routing.php.
 * The package loads before marko/routing, the order in which an empty default in marko/routing would wipe it.
 */
function unhandledExceptionBootVendorReporter(
    string $base,
): void {
    $namespace = 'UnhandledExceptionVendorReporter' . bin2hex(random_bytes(6));
    $package = "$base/vendor/acme/reporter";
    mkdir("$package/src", 0755, true);
    mkdir("$package/config", 0755);
    file_put_contents(
        "$package/composer.json",
        json_encode([
            'name' => 'acme/reporter',
            'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
            'extra' => ['marko' => ['module' => true]],
        ], JSON_THROW_ON_ERROR),
    );
    file_put_contents(
        "$package/module.php",
        '<?php return ' . var_export(['sequence' => ['before' => ['marko/routing']]], true) . ';',
    );
    file_put_contents(
        "$package/config/routing.php",
        '<?php return ' . var_export([
            'error_reporters' => ['vendor' => "$namespace\\VendorReporter"],
        ], true) . ';',
    );
    file_put_contents("$package/src/VendorReporter.php", <<<PHP
        <?php

        declare(strict_types=1);

        namespace $namespace;

        use Marko\\Errors\\Contracts\\ErrorReporterInterface;
        use Marko\\Errors\\ErrorReport;

        class VendorReporter implements ErrorReporterInterface
        {
            public function report(
                ErrorReport \$report,
            ): void {
                file_put_contents(
                    dirname(__DIR__, 4) . '/reports.log',
                    json_encode(['Vendor', \$report->throwable->getMessage()]) . "\\n",
                    FILE_APPEND,
                );
            }

            public function shouldReport(
                ErrorReport \$report,
            ): bool {
                return true;
            }
        }
        PHP);
    // Nothing autoloads the temporary vendor/
    require_once "$package/src/VendorReporter.php";
}

describe('the unhandled exception handler through the booted app', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        foreach (
            [
                'APP_ENV',
                'MARKO_ENV',
                'DISCOVERY_CACHE_ENABLED',
                'DISCOVERY_CACHE_PATH',
            ] as $key
        ) {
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
            unhandledExceptionBootCleanup($this->base);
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

    it(
        'calls every configured reporter once, in order, with the method, path and route of the request',
        function (): void {
            ['base' => $this->base, 'namespace' => $namespace] = unhandledExceptionBootProject(
                ['FirstReporter', 'SecondReporter'],
            );
            $this->app = Application::boot($this->base);

            expect(fn () => $this->app->router->handle(unhandledExceptionBootRequest('/boom?token=secret')))
                ->toThrow(RuntimeException::class, 'boom');

            $route = "$namespace\\ShopController::boom";

            expect(unhandledExceptionBootReports($this->base))->toBe([
                ['First', 'boom', 'GET', '/boom', $route],
                ['Second', 'boom', 'GET', '/boom', $route],
            ]);
        },
    );

    it(
        'lets a vendor package bind its own handler',
        function (string $sequenceKey): void {
            ['base' => $this->base] = unhandledExceptionBootProject(['FirstReporter']);
            $namespace = 'UnhandledExceptionVendor' . bin2hex(random_bytes(6));
            $package = "$this->base/vendor/acme/handler";
            mkdir("$package/src", 0755, true);
            file_put_contents(
                "$package/composer.json",
                json_encode([
                    'name' => 'acme/handler',
                    'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
                    'extra' => ['marko' => ['module' => true]],
                ], JSON_THROW_ON_ERROR),
            );
            file_put_contents(
                "$package/module.php",
                '<?php return ' . var_export([
                    'bindings' => [
                        UnhandledExceptionHandlerInterface::class => "$namespace\\VendorHandler",
                    ],
                    'sequence' => [$sequenceKey => ['marko/routing']],
                ], true) . ';',
            );
            file_put_contents("$package/src/VendorHandler.php", <<<PHP
                <?php

                declare(strict_types=1);

                namespace $namespace;

                use Marko\\Routing\\Http\\Request;
                use Marko\\Routing\\Http\\Response;
                use Marko\\Routing\\Http\\UnhandledExceptionHandlerInterface;
                use Throwable;

                class VendorHandler implements UnhandledExceptionHandlerInterface
                {
                    public function report(
                        Throwable \$exception,
                        Request \$request,
                    ): void {
                        file_put_contents(
                            dirname(__DIR__, 4) . '/reports.log',
                            json_encode(['Vendor', \$exception->getMessage()]) . "\\n",
                            FILE_APPEND,
                        );
                    }

                    public function render(
                        Throwable \$exception,
                        Request \$request,
                    ): ?Response {
                        return new Response('vendor page', 500);
                    }
                }
                PHP);
            // Nothing autoloads the temporary vendor/
            require_once "$package/src/VendorHandler.php";

            $this->app = Application::boot($this->base);
            $names = array_map(
                static fn (ModuleManifest $module): string => $module->name,
                $this->app->modules,
            );
            $routing = array_search('marko/routing', $names, true);
            $vendor = array_search('acme/handler', $names, true);

            $response = $this->app->router->handle(unhandledExceptionBootRequest('/boom'));

            expect($sequenceKey === 'after' ? $vendor > $routing : $vendor < $routing)->toBeTrue()
                ->and($response->statusCode())->toBe(500)
                ->and($response->body())->toBe('vendor page')
                ->and(unhandledExceptionBootReports($this->base))->toBe([['Vendor', 'boom']]);
        },
    )->with(['loads after marko/routing' => ['after'], 'loads before marko/routing' => ['before']]);

    it('lets the exception reach the global handler when no reporter is configured', function (): void {
        $this->base = unhandledExceptionBootProject()['base'];
        $this->app = Application::boot($this->base);

        expect(fn () => $this->app->router->handle(unhandledExceptionBootRequest('/boom')))
            ->toThrow(RuntimeException::class, 'boom')
            ->and(unhandledExceptionBootReports($this->base))->toBeEmpty();
    });

    it('calls the reporters of a package and of the app', function (): void {
        ['base' => $this->base] = unhandledExceptionBootProject(['FirstReporter']);
        unhandledExceptionBootVendorReporter($this->base);
        $this->app = Application::boot($this->base);

        expect(fn () => $this->app->router->handle(unhandledExceptionBootRequest('/boom')))
            ->toThrow(RuntimeException::class, 'boom');

        $reported = array_column(unhandledExceptionBootReports($this->base), 0);
        sort($reported);

        expect($reported)->toBe(['First', 'Vendor']);
    });

    it('calls no reporter when the app sets an empty map', function (): void {
        ['base' => $this->base] = unhandledExceptionBootProject([]);
        unhandledExceptionBootVendorReporter($this->base);
        $this->app = Application::boot($this->base);

        expect(fn () => $this->app->router->handle(unhandledExceptionBootRequest('/boom')))
            ->toThrow(RuntimeException::class, 'boom')
            ->and(unhandledExceptionBootReports($this->base))->toBeEmpty();
    });

    it('sends the response of an app handler that overrides render', function (): void {
        $this->base = unhandledExceptionBootProject(
            reporters: ['FirstReporter'],
            classes: [
                'ErrorPageHandler' => <<<'PHP'
                    <?php

                    declare(strict_types=1);

                    namespace {ns};

                    use Marko\Core\Attributes\Preference;
                    use Marko\Routing\Http\Request;
                    use Marko\Routing\Http\Response;
                    use Marko\Routing\Http\UnhandledExceptionHandler;
                    use Throwable;

                    #[Preference(replaces: UnhandledExceptionHandler::class)]
                    class ErrorPageHandler extends UnhandledExceptionHandler
                    {
                        public function render(
                            Throwable $exception,
                            Request $request,
                        ): ?Response {
                            return new Response('something went wrong', 500);
                        }
                    }
                    PHP,
                'StampMiddleware' => <<<'PHP'
                    <?php

                    declare(strict_types=1);

                    namespace {ns};

                    use Marko\Routing\Http\Request;
                    use Marko\Routing\Http\Response;
                    use Marko\Routing\Middleware\MiddlewareInterface;

                    class StampMiddleware implements MiddlewareInterface
                    {
                        public function handle(
                            Request $request,
                            callable $next,
                        ): Response {
                            return $next($request)->withHeader('X-Stamp', 'outer');
                        }
                    }
                    PHP,
            ],
            globalMiddleware: ['StampMiddleware'],
        )['base'];
        $this->app = Application::boot($this->base);

        $response = $this->app->router->handle(unhandledExceptionBootRequest('/boom'));

        expect($response->statusCode())->toBe(500)
            ->and($response->body())->toBe('something went wrong')
            ->and($response->headers())->toHaveKey('X-Stamp')
            ->and(unhandledExceptionBootReports($this->base))->toHaveCount(1);
    });
});
