<?php

declare(strict_types=1);

namespace Marko\Log\Tests\Feature;

use Marko\Core\Application;
use Marko\Routing\Exceptions\ErrorReporterException;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;
use Marko\Routing\RoutingConfig;
use RuntimeException;
use Throwable;

/**
 * Build a project whose vendor/marko/* link to this monorepo, with an app module holding a
 * controller that throws and no config for logging, so the real module.php and config files run.
 *
 * @param string $message Message of the exception the /boom controller throws; make it unique to count it
 * @param array<string, string> $reporters The app's routing.error_reporters, name => class; {ns} stands for the namespace
 * @param array<string, string> $classes More classes of the app module by short name; {ns} and {message} stand for
 *        the namespace and the message. A class named ShopController replaces the default controller
 * @param list<string> $globalMiddleware Short names of classes in $classes to register as global middleware
 * @param array<string, string> $vendorFailingReporters Vendor packages that each add a reporter that fails to the map,
 *        name => 'before' or 'after': whether the package loads before or after marko/log, so its entry comes first or last
 * @param list<string> $packages Packages linked into vendor/marko
 * @return string Project base path
 */
function unexpectedExceptionLogProject(
    string $message = 'boom',
    array $reporters = [],
    array $classes = [],
    array $globalMiddleware = [],
    array $vendorFailingReporters = [],
    array $packages = ['core', 'config', 'clock', 'errors', 'routing', 'log', 'log-file'],
): string {
    $root = dirname(__DIR__, 4);
    $id = bin2hex(random_bytes(6));
    $namespace = "UnexpectedExceptionLog$id";
    $base = sys_get_temp_dir() . "/marko-unexpected-exception-log-$id";

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir("$base/app/shop/src", 0755, true);

    foreach ($packages as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    $routingConfig = ['signing' => ['key' => str_repeat('k', 32)]];

    if ($reporters !== []) {
        $routingConfig['error_reporters'] = array_map(
            static fn (string $class): string => str_replace('{ns}', $namespace, $class),
            $reporters,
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
                throw new RuntimeException('$message');
            }
        }
        PHP);

    foreach ($classes as $name => $source) {
        file_put_contents(
            "$base/app/shop/src/$name.php",
            str_replace(['{ns}', '{message}'], [$namespace, $message], $source),
        );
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

    foreach ($vendorFailingReporters as $name => $position) {
        unexpectedExceptionLogVendorFailingReporter($base, $name, $position);
    }

    return $base;
}

/**
 * Add a vendor package that contributes a reporter that fails, through its own config/routing.php.
 */
function unexpectedExceptionLogVendorFailingReporter(
    string $base,
    string $name,
    string $position,
): void {
    $namespace = 'UnexpectedExceptionLogVendor' . bin2hex(random_bytes(6));
    $package = "$base/vendor/acme/$name";
    mkdir("$package/src", 0755, true);
    mkdir("$package/config", 0755);
    file_put_contents($package . '/composer.json', json_encode([
        'name' => "acme/$name",
        'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
        'extra' => ['marko' => ['module' => true]],
    ], JSON_THROW_ON_ERROR));
    file_put_contents(
        "$package/module.php",
        '<?php return ' . var_export(['sequence' => [$position => ['marko/log']]], true) . ';',
    );
    file_put_contents(
        "$package/config/routing.php",
        '<?php return ' . var_export(['error_reporters' => [$name => "$namespace\\FailingReporter"]], true) . ';',
    );
    file_put_contents(
        "$package/src/FailingReporter.php",
        str_replace('{ns}', $namespace, unexpectedExceptionLogFailingReporter()['FailingReporter']),
    );
    // Nothing autoloads the temporary vendor/
    require_once "$package/src/FailingReporter.php";
}

/**
 * Delete a project built by unexpectedExceptionLogProject(). Symlinks are unlinked, never followed.
 */
function unexpectedExceptionLogCleanup(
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
            unexpectedExceptionLogCleanup("$path/$item");
        }
    }

    rmdir($path);
}

/**
 * Every line of every file in the project's log directory.
 *
 * @return list<string>
 */
function unexpectedExceptionLogLines(
    string $base,
): array {
    $lines = [];

    foreach (glob("$base/storage/logs/*.log") ?: [] as $file) {
        array_push($lines, ...file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []);
    }

    return $lines;
}

/**
 * Write the log as one JSON object per line, so a test can read the exception in the context.
 */
function unexpectedExceptionLogAsJson(): void
{
    $_ENV['LOG_FORMATTER'] = 'json';
    putenv('LOG_FORMATTER=json');
}

/**
 * The number of log lines whose context holds an exception with this message, as `exception` or
 * as one of its previous exceptions. A line that only names the exception in its text does not count.
 */
function unexpectedExceptionLogRecordCount(
    string $base,
    string $message,
): int {
    $count = 0;

    foreach (unexpectedExceptionLogLines($base) as $line) {
        $record = json_decode($line, true, flags: JSON_THROW_ON_ERROR);

        for ($exception = $record['context']['exception'] ?? null; is_array(
            $exception,
        ); $exception = $exception['previous'] ?? null) {
            if (($exception['message'] ?? null) === $message) {
                $count++;

                break;
            }
        }
    }

    return $count;
}

/**
 * The number of full copies (message followed by a stack trace) of an exception in PHP's error log.
 */
function unexpectedExceptionLogFullCopies(
    string $errorLog,
    string $message,
): int {
    return preg_match_all('/' . preg_quote($message, '/') . ' in [^\n]+:\d+\nStack trace:/', $errorLog);
}

/**
 * Send a GET request through the router with PHP's error log pointed at a file of the test.
 *
 * @return array{response: ?Response, thrown: ?Throwable, errorLog: string}
 */
function unexpectedExceptionLogSend(
    Application $app,
    string $uri,
): array {
    $directory = sys_get_temp_dir() . '/unexpected-exception-log-error-' . bin2hex(random_bytes(8));
    mkdir($directory);
    $file = "$directory/error.log";
    $previousLog = ini_set('error_log', $file);
    $response = null;
    $thrown = null;

    try {
        $response = $app->router->handle(new Request(server: [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => $uri,
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_HOST' => 'shop.example',
        ]));
    } catch (Throwable $exception) {
        $thrown = $exception;
    } finally {
        ini_set('error_log', $previousLog === false ? '' : $previousLog);
    }

    $errorLog = is_file($file) ? (string) file_get_contents($file) : '';

    if (is_file($file)) {
        unlink($file);
    }

    rmdir($directory);

    return ['response' => $response, 'thrown' => $thrown, 'errorLog' => $errorLog];
}

/**
 * The class of an app middleware that runs the next one inside try/catch.
 *
 * @param string $catch Statements of the catch block; the exception is $exception
 * @param string $constructor Constructor of the class, to have services injected
 * @param string $uses Extra use statements for the constructor and the catch block
 * @return array<string, string> The class by short name, for the classes of unexpectedExceptionLogProject()
 */
function unexpectedExceptionLogMiddleware(
    string $name,
    string $catch,
    string $constructor = '',
    string $uses = '',
): array {
    return [$name => str_replace(
        ['{name}', '{catch}', '{constructor}', '{uses}'],
        [$name, $catch, $constructor, $uses],
        <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace {ns};

            use Marko\Routing\Http\Request;
            use Marko\Routing\Http\Response;
            use Marko\Routing\Middleware\MiddlewareInterface;
            use RuntimeException;
            use Throwable;
            {uses}

            class {name} implements MiddlewareInterface
            {
                {constructor}

                public function handle(
                    Request $request,
                    callable $next,
                ): Response {
                    try {
                        return $next($request);
                    } catch (Throwable $exception) {
                        {catch}
                    }
                }
            }
            PHP,
    )];
}

/**
 * An app middleware that logs the exception through the logger, as the app's own code would.
 *
 * @return array<string, string>
 */
function unexpectedExceptionLogLoggingMiddleware(
    string $name,
    string $afterLogging,
    string $extraConstructorParameters = '',
    string $extraUses = '',
): array {
    return unexpectedExceptionLogMiddleware(
        $name,
        "\$this->logger->error('caught {message}', ['exception' => \$exception]);\n$afterLogging",
        "public function __construct(private LoggerInterface \$logger$extraConstructorParameters) {}",
        "use Marko\\Log\\Contracts\\LoggerInterface;\n$extraUses",
    );
}

/**
 * An app handler that replaces the default one and renders a page.
 *
 * @return array<string, string>
 */
function unexpectedExceptionLogPageHandler(): array
{
    return ['ErrorPageHandler' => <<<'PHP'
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
        PHP];
}

/**
 * A reporter of the app that runs and fails.
 *
 * @return array<string, string>
 */
function unexpectedExceptionLogFailingReporter(): array
{
    return ['FailingReporter' => <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace {ns};

        use Marko\Errors\Contracts\ErrorReporterInterface;
        use Marko\Errors\ErrorReport;
        use RuntimeException;

        class FailingReporter implements ErrorReporterInterface
        {
            public function report(
                ErrorReport $report,
            ): void {
                throw new RuntimeException('the reporter broke');
            }

            public function shouldReport(
                ErrorReport $report,
            ): bool {
                return true;
            }
        }
        PHP];
}

/**
 * A reporter of the app that writes the message of what it is given to reports.log in the project.
 *
 * @return array<string, string>
 */
function unexpectedExceptionLogRecordingReporter(): array
{
    return ['RecordingReporter' => <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace {ns};

        use Marko\Errors\Contracts\ErrorReporterInterface;
        use Marko\Errors\ErrorReport;

        class RecordingReporter implements ErrorReporterInterface
        {
            public function report(
                ErrorReport $report,
            ): void {
                file_put_contents(dirname(__DIR__, 3) . '/reports.log', $report->throwable->getMessage() . "\n", FILE_APPEND);
            }

            public function shouldReport(
                ErrorReport $report,
            ): bool {
                return true;
            }
        }
        PHP];
}

describe('the log reporter through the booted app', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        foreach ([
            'APP_ENV',
            'MARKO_ENV',
            'DISCOVERY_CACHE_ENABLED',
            'DISCOVERY_CACHE_PATH',
            'LOG_HANDLERS',
            'LOG_FORMATTER',
            'LOG_PATH',
            'LOG_LEVEL',
            'LOG_CHANNEL',
            'LOG_MAX_FILES',
            'LOG_MAX_FILE_SIZE',
            'LOG_UNHANDLED_EXCEPTIONS',
        ] as $key) {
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
            unexpectedExceptionLogCleanup($this->base);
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

    it('logs an unexpected exception of a booted app', function (): void {
        $this->base = unexpectedExceptionLogProject();
        $this->app = Application::boot($this->base);
        $request = new Request(server: [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/boom?token=secret',
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_HOST' => 'shop.example',
        ]);

        expect(fn () => $this->app->router->handle($request))
            ->toThrow(RuntimeException::class, 'boom');

        $lines = unexpectedExceptionLogLines($this->base);

        expect($lines)->toHaveCount(1)
            ->and($lines[0])->toContain('app.ERROR: RuntimeException: boom')
            ->and($lines[0])->toContain('"path":"/boom"')
            ->and($lines[0])->not->toContain('secret');
    });

    it(
        'makes exactly one record of an unexpected exception',
        /**
         * @param array<string, mixed> $project Arguments of unexpectedExceptionLogProject()
         * @param class-string<Throwable>|null $thrown The class that reaches the caller, or null when a response does
         * @param string|null $errorLogHas Text the scenario must have left in PHP's error log
         * @param list<string>|null $order The names in routing.error_reporters, in the order they run
         */
        function (
            array $project,
            ?string $thrown,
            ?string $body,
            ?string $errorLogHas = null,
            ?array $order = null,
        ): void {
            $message = 'unexpected-' . bin2hex(random_bytes(8));
            $this->base = unexpectedExceptionLogProject(...[...$project, 'message' => $message]);
            unexpectedExceptionLogAsJson();
            $this->app = Application::boot($this->base);

            $result = unexpectedExceptionLogSend($this->app, '/boom');

            expect(
                $order === null ? null : array_keys(
                    $this->app->container->get(RoutingConfig::class)->errorReporters(),
                ),
            )
                ->toBe($order)
                ->and($result['thrown'] === null ? null : $result['thrown']::class)->toBe($thrown)
                ->and($result['response']?->body())->toBe($body)
                ->and($errorLogHas === null
                || str_contains($result['errorLog'], $errorLogHas))->toBeTrue(
                    $result['errorLog'],
                )
                ->and(
                    unexpectedExceptionLogRecordCount($this->base, $message)
                    + unexpectedExceptionLogFullCopies($result['errorLog'], $message),
                )->toBe(1)
                // The one record is in the app's log, not a copy in PHP's error log
                ->and(unexpectedExceptionLogFullCopies($result['errorLog'], $message))->toBe(0);
        },
    )->with([
        'no app handling' => [[], RuntimeException::class, null],
        'a middleware that catches, logs and answers' => [
            [
                'classes' => unexpectedExceptionLogLoggingMiddleware(
                    'LogAndAnswer',
                    "return new Response('answered', 500);",
                ),
                'globalMiddleware' => ['LogAndAnswer'],
            ],
            null,
            'answered',
        ],
        'a page from an app handler, with an outer catch-all that logs' => [
            [
                'classes' => [
                    ...unexpectedExceptionLogPageHandler(),
                    ...unexpectedExceptionLogLoggingMiddleware(
                        'CatchAll',
                        "return new Response('caught by the app', 500);",
                    ),
                ],
                'globalMiddleware' => ['CatchAll'],
            ],
            null,
            'something went wrong',
        ],
        'an exception rethrown through several middleware' => [
            [
                'classes' => [
                    ...unexpectedExceptionLogMiddleware('RethrowOuter', 'throw $exception;'),
                    ...unexpectedExceptionLogMiddleware('RethrowMiddle', 'throw $exception;'),
                    ...unexpectedExceptionLogMiddleware('RethrowInner', 'throw $exception;'),
                ],
                'globalMiddleware' => ['RethrowOuter', 'RethrowMiddle', 'RethrowInner'],
            ],
            RuntimeException::class,
            null,
        ],
        'a middleware that logs the exception, marks it as logged and throws it again' => [
            [
                'classes' => unexpectedExceptionLogLoggingMiddleware(
                    'LogMarkAndRethrow',
                    "\$this->loggedExceptions->add(\$exception);\nthrow \$exception;",
                    ', private LoggedExceptions $loggedExceptions',
                    'use Marko\Core\Error\LoggedExceptions;',
                ),
                'globalMiddleware' => ['LogMarkAndRethrow'],
            ],
            RuntimeException::class,
            null,
        ],
        'a controller that sends a second request through the router, whose action throws' => [
            [
                'classes' => [
                    'ShopController' => <<<'PHP'
                        <?php

                        declare(strict_types=1);

                        namespace {ns};

                        use Marko\Routing\Attributes\Get;
                        use Marko\Routing\Http\Request;
                        use Marko\Routing\Http\Response;
                        use Marko\Routing\Router;

                        class ShopController
                        {
                            public function __construct(
                                private Router $router,
                            ) {}

                            #[Get('/boom')]
                            public function boom(): Response
                            {
                                return $this->router->handle(new Request(server: [
                                    'REQUEST_METHOD' => 'GET',
                                    'REQUEST_URI' => '/inner',
                                    'REMOTE_ADDR' => '10.0.0.1',
                                    'HTTP_HOST' => 'shop.example',
                                ]));
                            }
                        }
                        PHP,
                    'InnerController' => <<<'PHP'
                        <?php

                        declare(strict_types=1);

                        namespace {ns};

                        use Marko\Routing\Attributes\Get;
                        use RuntimeException;

                        class InnerController
                        {
                            #[Get('/inner')]
                            public function inner(): never
                            {
                                throw new RuntimeException('{message}');
                            }
                        }
                        PHP,
                ],
            ],
            RuntimeException::class,
            null,
        ],
        'a reporter that fails, after log in the map' => [
            [
                'reporters' => ['failing' => '{ns}\FailingReporter'],
                'classes' => unexpectedExceptionLogFailingReporter(),
            ],
            RuntimeException::class,
            null,
            'Error reporter',
            ['log', 'failing'],
        ],
        'a reporter that fails, before log in the map' => [
            ['vendorFailingReporters' => ['early' => 'before']],
            RuntimeException::class,
            null,
            'Error reporter',
            ['early', 'log'],
        ],
        'a reporter class that does not exist, next to log' => [
            ['reporters' => ['missing' => '{ns}\DoesNotExist']],
            ErrorReporterException::class,
            null,
            'DoesNotExist',
            ['log', 'missing'],
        ],
        'an exception wrapped by a middleware' => [
            [
                'classes' => unexpectedExceptionLogMiddleware(
                    'Wrap',
                    "throw new RuntimeException('wrapped', 0, \$exception);",
                ),
                'globalMiddleware' => ['Wrap'],
            ],
            RuntimeException::class,
            null,
        ],
    ]);

    it('logs nothing when LOG_UNHANDLED_EXCEPTIONS is false', function (): void {
        $message = 'unexpected-' . bin2hex(random_bytes(8));
        $this->base = unexpectedExceptionLogProject(
            message: $message,
            reporters: ['recording' => '{ns}\RecordingReporter'],
            classes: unexpectedExceptionLogRecordingReporter(),
        );
        $_ENV['LOG_UNHANDLED_EXCEPTIONS'] = 'false';
        putenv('LOG_UNHANDLED_EXCEPTIONS=false');
        $this->app = Application::boot($this->base);

        $result = unexpectedExceptionLogSend($this->app, '/boom');

        expect($result['thrown']?->getMessage())->toBe($message)
            ->and(unexpectedExceptionLogLines($this->base))->toBeEmpty()
            ->and(unexpectedExceptionLogFullCopies($result['errorLog'], $message))->toBe(0)
            ->and(file_get_contents("$this->base/reports.log"))->toBe("$message\n");
    });

    it('sends the exception to the PHP error log when no log handler is installed', function (): void {
        $message = 'unexpected-' . bin2hex(random_bytes(8));
        $this->base = unexpectedExceptionLogProject(
            message: $message,
            packages: ['core', 'config', 'clock', 'errors', 'routing', 'log'],
        );
        $this->app = Application::boot($this->base);

        $result = unexpectedExceptionLogSend($this->app, '/boom');

        expect($result['thrown'])->toBeInstanceOf(RuntimeException::class)
            ->and($result['thrown']->getMessage())->toBe($message)
            ->and($result['errorLog'])->toContain('LogErrorReporter')
            ->and(unexpectedExceptionLogFullCopies($result['errorLog'], $message))->toBe(1)
            ->and(unexpectedExceptionLogLines($this->base))->toBeEmpty();
    });
});
