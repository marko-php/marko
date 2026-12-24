<?php

declare(strict_types=1);

use Marko\Core\Environment\AppEnvironment;
use Marko\Core\Error\BootstrapErrorHandler;
use Marko\Core\Exceptions\MarkoException;
use Marko\Core\Exceptions\UnencodableValueException;
use Marko\Core\Support\ErrorCapture;
use PHPUnit\Framework\Assert;

const BOOTSTRAP_HANDLER_NEGOTIATION_KEYS = ['HTTP_ACCEPT', 'CONTENT_TYPE', 'HTTP_CONTENT_TYPE'];

function bootstrapHandlerRender(
    BootstrapErrorHandler $handler,
    Throwable $throwable,
): string {
    $originalLog = ini_get('error_log');
    $logFile = sys_get_temp_dir() . '/marko-bootstrap-log-' . bin2hex(random_bytes(8));
    ini_set('error_log', $logFile);

    ob_start();

    try {
        $handler->handle($throwable);
    } finally {
        $output = (string) ob_get_clean();
        ini_set('error_log', (string) $originalLog);

        if (is_file($logFile)) {
            unlink($logFile);
        }
    }

    return $output;
}

function bootstrapTraceThrowWith(
    #[SensitiveParameter] string $password,
    string $visible,
): never {
    throw new RuntimeException('connection failed', 0, new LogicException('inner cause'));
}

function bootstrapTraceException(
    string $ignoreArgs,
): RuntimeException {
    $originalArgs = ini_get('zend.exception_ignore_args');
    ini_set('zend.exception_ignore_args', $ignoreArgs);

    try {
        bootstrapTraceThrowWith('sens-pw-4711', 'plain-arg-0815');
    } catch (RuntimeException $exception) {
        return $exception;
    } finally {
        ini_set('zend.exception_ignore_args', (string) $originalArgs);
    }
}

function bootstrapTraceLog(
    Throwable $throwable,
): string {
    $originalLen = ini_get('zend.exception_string_param_max_len');
    ini_set('zend.exception_string_param_max_len', '15');
    $originalLog = ini_get('error_log');
    $logFile = sys_get_temp_dir() . '/marko-bootstrap-log-' . bin2hex(random_bytes(8));
    ini_set('error_log', $logFile);

    ob_start();

    try {
        (new BootstrapErrorHandler(new AppEnvironment([])))->handle($throwable);
    } finally {
        ob_end_clean();
        ini_set('error_log', (string) $originalLog);
        ini_set('zend.exception_string_param_max_len', (string) $originalLen);
    }

    $log = (string) file_get_contents($logFile);
    unlink($logFile);

    return $log;
}

/**
 * Fails a boot in development on a real web server, optionally after HTML was already sent.
 *
 * @return array{headers: array<int, string>, body: string}
 */
function bootstrapHandlerWebResponse(
    bool $htmlSentFirst,
): array {
    static $responses = [];

    if (isset($responses[(int) $htmlSentFirst])) {
        return $responses[(int) $htmlSentFirst];
    }

    $directory = sys_get_temp_dir() . '/marko-bootstrap-web-' . bin2hex(random_bytes(8));
    mkdir($directory);
    $script = $directory . '/index.php';
    $serverLog = $directory . '/server.log';
    $autoload = dirname(__DIR__, 5) . '/vendor/autoload.php';
    $sendHtml = $htmlSentFirst ? "echo '<p>report</p>'; flush();" : '';

    file_put_contents($script, <<<PHP
        <?php

        declare(strict_types=1);

        require '$autoload';

        \$handler = new Marko\\Core\\Error\\BootstrapErrorHandler(
            new Marko\\Core\\Environment\\AppEnvironment(['APP_ENV' => 'local']),
        );
        \$handler->register();
        $sendHtml

        throw new Marko\\Core\\Exceptions\\MarkoException(
            message: "<i>It's \\"the\\" message</i>",
            context: '<b>"ctx"</b>',
            suggestion: "<script>it's</script>",
        );
        PHP);

    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) stream_socket_get_name($probe, false), strlen('127.0.0.1:'));
    fclose($probe);

    $environment = array_diff_key(
        getenv(),
        array_flip(['PARATEST', 'TEST_TOKEN', 'UNIQUE_TEST_TOKEN']),
        array_filter(
            getenv(),
            str_starts_with(?, 'PEST_PARALLEL'),
            ARRAY_FILTER_USE_KEY,
        ),
    );
    $process = proc_open(
        [PHP_BINARY, '-S', "127.0.0.1:$port", $script],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', $serverLog, 'w'], 2 => ['file', $serverLog, 'w']],
        $pipes,
        $directory,
        $environment,
    );

    try {
        $deadline = microtime(true) + 10;

        while (
            ($connection = ErrorCapture::run($refusal, fn (): mixed => stream_socket_client("tcp://127.0.0.1:$port")))
            === false
        ) {
            Assert::assertLessThan($deadline, microtime(true), $refusal . "\n" . file_get_contents($serverLog));
            usleep(20000);
        }

        fclose($connection);

        $body = (string) file_get_contents(
            "http://127.0.0.1:$port/",
            false,
            stream_context_create(['http' => ['ignore_errors' => true]]),
        );
        $headers = http_get_last_response_headers() ?? [];
    } finally {
        proc_terminate($process);
        proc_close($process);
        unlink($script);
        unlink($serverLog);
        rmdir($directory);
    }

    return $responses[(int) $htmlSentFirst] = ['headers' => $headers, 'body' => $body];
}

/**
 * Registers a bootstrap handler above an error handler of the test's own, so that nothing the handler
 * passes on reaches PHPUnit's error handler below.
 */
function bootstrapCollector(
    ?Closure $previous,
): BootstrapErrorHandler {
    set_error_handler($previous);
    $handler = new BootstrapErrorHandler(new AppEnvironment([]));
    $handler->register();
    error_reporting(E_ALL);

    return $handler;
}

/**
 * Calls the active error handler the way PHP would, without triggering a real error.
 */
function bootstrapRaise(
    int $level,
): mixed {
    return (get_error_handler())($level, 'Old API used', '/app/module.php', 3);
}

describe('BootstrapErrorHandler', function (): void {
    beforeEach(function (): void {
        $this->collector = null;
        $this->originalServer = [];

        foreach (BOOTSTRAP_HANDLER_NEGOTIATION_KEYS as $key) {
            $this->originalServer[$key] = $_SERVER[$key] ?? null;
            unset($_SERVER[$key]);
        }

        $this->originalDisplayErrors = ini_get('display_errors');
        $this->originalErrorReporting = error_reporting();
        $this->originalErrorHandler = get_error_handler();
    });

    afterEach(function (): void {
        $this->collector?->unregister();

        // Pop whatever a test left above the error handler it started with
        $pops = 0;

        while (
            get_error_handler() !== $this->originalErrorHandler
            && $pops++ < 10
        ) {
            restore_error_handler();
        }

        error_reporting($this->originalErrorReporting);

        foreach ($this->originalServer as $key => $value) {
            if ($value === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $value;
            }
        }

        ini_set('display_errors', (string) $this->originalDisplayErrors);
    });

    it('renders JSON for a JSON body without an Accept header', function (): void {
        $_SERVER['CONTENT_TYPE'] = 'application/json';
        $handler = new BootstrapErrorHandler(new AppEnvironment(['APP_ENV' => 'production']));

        $output = bootstrapHandlerRender($handler, new RuntimeException('secret detail'));

        expect($output)->toBe('{"message":"Server Error"}');
    });

    it('renders a JSON body when the message, context or suggestion has invalid UTF-8', function (
        MarkoException $exception,
    ): void {
        $_SERVER['HTTP_ACCEPT'] = 'application/json';
        $handler = new BootstrapErrorHandler(new AppEnvironment(['APP_ENV' => 'local']));

        $output = bootstrapHandlerRender($handler, $exception);
        $body = json_decode($output, true);

        expect($body)->toBeArray()
            ->and($body['message'])->toBe('Server Error')
            ->and(json_encode($body, JSON_UNESCAPED_UNICODE))->toContain("\u{FFFD}");
    })->with([
        'message' => [new MarkoException("bad \xB1 byte")],
        'context' => [new MarkoException(message: 'The message', context: "bad \xB1 byte")],
        'suggestion' => [new MarkoException(message: 'The message', suggestion: "bad \xB1 byte")],
    ]);

    it('matches the Accept header without regard to case', function (): void {
        $_SERVER['HTTP_ACCEPT'] = 'Application/JSON';
        $handler = new BootstrapErrorHandler(new AppEnvironment([]));

        $output = bootstrapHandlerRender($handler, new RuntimeException('secret detail'));

        expect($output)->toBe('{"message":"Server Error"}');
    });

    it('renders text when the Accept header refuses JSON with q=0', function (): void {
        $_SERVER['HTTP_ACCEPT'] = 'application/json;q=0';
        $handler = new BootstrapErrorHandler(new AppEnvironment([]));

        $output = bootstrapHandlerRender($handler, new RuntimeException('secret detail'));

        expect($output)->toBe("Server Error\n");
    });

    it('renders a generic message without details outside development', function (): void {
        $handler = new BootstrapErrorHandler(new AppEnvironment([]));

        $output = bootstrapHandlerRender($handler, new RuntimeException('secret /var/www/app detail'));

        expect($output)->toBe("Server Error\n");
    });

    it('renders a generic JSON body when the request accepts JSON outside development', function (): void {
        $_SERVER['HTTP_ACCEPT'] = 'application/json';
        $handler = new BootstrapErrorHandler(new AppEnvironment(['APP_ENV' => 'production']));

        $output = bootstrapHandlerRender($handler, new RuntimeException('secret detail'));

        expect($output)->toBe('{"message":"Server Error"}');
    });

    it('shows the context and suggestion of a MarkoException in development', function (): void {
        $handler = new BootstrapErrorHandler(new AppEnvironment(['APP_ENV' => 'local']));

        $output = bootstrapHandlerRender(
            $handler,
            new MarkoException(
                message: 'The message',
                context: 'The context',
                suggestion: 'The suggestion',
            ),
        );

        expect($output)->toBe(
            "Server Error: Marko\\Core\\Exceptions\\MarkoException: The message\n"
            . "Context: The context\n"
            . "Suggestion: The suggestion\n",
        );
    });

    it('shows the context and suggestion of an UnencodableValueException', function (): void {
        $handler = new BootstrapErrorHandler(new AppEnvironment(['APP_ENV' => 'local']));

        $output = bootstrapHandlerRender(
            $handler,
            new UnencodableValueException(
                message: 'The message',
                context: 'The context',
                suggestion: 'The suggestion',
            ),
        );

        expect($output)->toBe(
            "Server Error: Marko\\Core\\Exceptions\\UnencodableValueException: The message\n"
            . "Context: The context\n"
            . "Suggestion: The suggestion\n",
        );
    });

    it('shows quotes and tags as they are on the command line', function (): void {
        $handler = new BootstrapErrorHandler(new AppEnvironment(['APP_ENV' => 'local']));

        $output = bootstrapHandlerRender(
            $handler,
            new MarkoException(
                message: "<i>It's \"the\" message</i>",
                context: '<b>"ctx"</b>',
                suggestion: "<script>it's</script>\nsecond line",
            ),
        );

        expect($output)->toBe(
            "Server Error: Marko\\Core\\Exceptions\\MarkoException: <i>It's \"the\" message</i>\n"
            . "Context: <b>\"ctx\"</b>\n"
            . "Suggestion: <script>it's</script>\nsecond line\n",
        );
    });

    it('answers a web request with plain text that is not escaped', function (): void {
        $response = bootstrapHandlerWebResponse(false);
        $report = implode("\n", $response['headers']) . "\n\n" . $response['body'];

        expect($response['headers'])
            ->toContain('Content-Type: text/plain; charset=UTF-8')
            ->toContain('X-Content-Type-Options: nosniff')
            ->and(str_contains(
                $response['body'],
                "MarkoException: <i>It's \"the\" message</i>\nContext: <b>\"ctx\"</b>\nSuggestion: <script>it's</script>\n",
            ))->toBeTrue($report);
    });

    it('escapes the output when the headers were already sent', function (): void {
        $response = bootstrapHandlerWebResponse(true);
        $report = implode("\n", $response['headers']) . "\n\n" . $response['body'];

        expect(str_contains(
            $response['body'],
            'MarkoException: &lt;i&gt;It&#039;s &quot;the&quot; message&lt;/i&gt;'
            . "\nContext: &lt;b&gt;&quot;ctx&quot;&lt;/b&gt;\nSuggestion: &lt;script&gt;it&#039;s&lt;/script&gt;\n",
        ))->toBeTrue($report)
            ->and(str_contains($response['body'], '<script>'))->toBeFalse($report)
            ->and(str_contains($response['body'], '<p>report</p>'))->toBeTrue($report);
    });

    it('leaves out an empty context or suggestion', function (): void {
        $handler = new BootstrapErrorHandler(new AppEnvironment(['APP_ENV' => 'local']));
        $head = "Server Error: Marko\\Core\\Exceptions\\MarkoException: The message\n";

        $onlySuggestion = bootstrapHandlerRender(
            $handler,
            new MarkoException(message: 'The message', suggestion: 'The suggestion'),
        );
        $onlyContext = bootstrapHandlerRender(
            $handler,
            new MarkoException(message: 'The message', context: 'The context'),
        );
        $neither = bootstrapHandlerRender($handler, new MarkoException('The message'));

        expect($onlySuggestion)->toBe($head . "Suggestion: The suggestion\n")
            ->and($onlyContext)->toBe($head . "Context: The context\n")
            ->and($neither)->toBe($head);

        $_SERVER['HTTP_ACCEPT'] = 'application/json';
        $jsonHead = '{"message":"Server Error","exception":"Marko\\\\Core\\\\Exceptions\\\\MarkoException: The message"';

        $jsonOnlySuggestion = bootstrapHandlerRender(
            $handler,
            new MarkoException(message: 'The message', suggestion: 'The suggestion'),
        );
        $jsonOnlyContext = bootstrapHandlerRender(
            $handler,
            new MarkoException(message: 'The message', context: 'The context'),
        );
        $jsonNeither = bootstrapHandlerRender($handler, new MarkoException('The message'));

        expect($jsonOnlySuggestion)->toBe($jsonHead . ',"suggestion":"The suggestion"}')
            ->and($jsonOnlyContext)->toBe($jsonHead . ',"context":"The context"}')
            ->and($jsonNeither)->toBe($jsonHead . '}');
    });

    it('includes the context and suggestion in the JSON body in development', function (): void {
        $_SERVER['HTTP_ACCEPT'] = 'application/json';
        $handler = new BootstrapErrorHandler(new AppEnvironment(['APP_ENV' => 'local']));

        $output = bootstrapHandlerRender(
            $handler,
            new MarkoException(
                message: 'The message',
                context: 'The context',
                suggestion: 'The suggestion',
            ),
        );

        expect($output)->toBe(
            '{"message":"Server Error","exception":"Marko\\\\Core\\\\Exceptions\\\\MarkoException: The message",'
            . '"context":"The context","suggestion":"The suggestion"}',
        );
    });

    it('shows no details in production', function (): void {
        $exception = new MarkoException(
            message: 'The message',
            context: 'The context',
            suggestion: 'The suggestion',
        );
        $unset = new BootstrapErrorHandler(new AppEnvironment([]));
        $production = new BootstrapErrorHandler(new AppEnvironment(['APP_ENV' => 'production']));

        $textUnset = bootstrapHandlerRender($unset, $exception);
        $textProduction = bootstrapHandlerRender($production, $exception);

        $_SERVER['HTTP_ACCEPT'] = 'application/json';
        $jsonUnset = bootstrapHandlerRender($unset, $exception);
        $jsonProduction = bootstrapHandlerRender($production, $exception);

        expect($textUnset)->toBe("Server Error\n")
            ->and($textProduction)->toBe("Server Error\n")
            ->and($jsonUnset)->toBe('{"message":"Server Error"}')
            ->and($jsonProduction)->toBe('{"message":"Server Error"}');
    });

    it('writes the full exception to error_log', function (): void {
        $handler = new BootstrapErrorHandler(new AppEnvironment([]));
        $originalLog = ini_get('error_log');
        $logFile = sys_get_temp_dir() . '/marko-bootstrap-log-' . bin2hex(random_bytes(8));
        ini_set('error_log', $logFile);

        ob_start();
        $handler->handle(new RuntimeException('logged detail'));
        ob_end_clean();
        ini_set('error_log', (string) $originalLog);

        $log = (string) file_get_contents($logFile);
        unlink($logFile);

        expect($log)->toContain('RuntimeException: logged detail')
            ->and($log)->toContain('Stack trace');
    });

    it('writes the context and suggestion to the error log', function (): void {
        $log = bootstrapTraceLog(
            new MarkoException(
                message: 'The message',
                context: '<b>The context</b>',
                suggestion: "It's the suggestion",
            ),
        );

        expect($log)->toContain("\nContext: <b>The context</b>\nSuggestion: It's the suggestion\n")
            ->toEndWith("Suggestion: It's the suggestion\n")
            ->not->toEndWith("\n\n")
            ->and(strrpos($log, 'Stack trace'))->toBeLessThan(strpos($log, "\nContext: "))
            ->and(bootstrapTraceLog(new RuntimeException('plain')))->not->toContain('Context:');
    });

    it('logs boot failure call arguments when php.ini allows them', function (): void {
        $exception = bootstrapTraceException('0');

        $log = bootstrapTraceLog($exception);

        expect($log)->toContain("'plain-arg-0815'")
            ->toContain(
                'RuntimeException: connection failed in ' . $exception->getFile() . ':' . $exception->getLine(),
            )
            ->toContain('LogicException: inner cause')
            ->toContain('Stack trace');
    });

    it('masks a SensitiveParameter argument in the logged boot failure', function (): void {
        $log = bootstrapTraceLog(bootstrapTraceException('0'));

        expect($log)->toContain("'plain-arg-0815'")
            ->toContain('SensitiveParameterValue')
            ->not->toContain('sens-pw-4711');
    });

    it('logs no boot failure call arguments when zend.exception_ignore_args is on', function (): void {
        $log = bootstrapTraceLog(bootstrapTraceException('1'));

        expect($log)->toContain('bootstrapTraceThrowWith()')
            ->not->toContain('plain-arg-0815')
            ->not->toContain('SensitiveParameterValue');
    });

    it('turns display_errors off outside development when registered', function (): void {
        ini_set('display_errors', '1');
        $handler = new BootstrapErrorHandler(new AppEnvironment([]));

        $handler->register();
        $displayErrors = ini_get('display_errors');
        $handler->unregister();

        expect($displayErrors)->toBe('0');
    });

    it('leaves display_errors alone in development', function (): void {
        ini_set('display_errors', '1');
        $handler = new BootstrapErrorHandler(new AppEnvironment(['APP_ENV' => 'local']));

        $handler->register();
        $displayErrors = ini_get('display_errors');
        $handler->unregister();

        expect($displayErrors)->toBe('1');
    });

    it('installs itself as the active exception handler and removes itself on unregister', function (): void {
        $handler = new BootstrapErrorHandler(new AppEnvironment([]));

        $handler->register();
        $activeAfterRegister = $handler->isActive();
        $handler->unregister();

        expect($activeAfterRegister)->toBeTrue()
            ->and($handler->isActive())->toBeFalse();
    });

    it('does not remove a handler installed on top of it', function (): void {
        $handler = new BootstrapErrorHandler(new AppEnvironment([]));
        $other = static function (Throwable $throwable): void {};

        $handler->register();
        set_exception_handler($other);
        $handler->unregister();

        $current = set_exception_handler(null);
        restore_exception_handler();

        // Clean up: the other handler, then the bootstrap one underneath it
        restore_exception_handler();
        restore_exception_handler();

        expect($current)->toBe($other);
    });

    it('collects a deprecation raised while the bootstrap handler is registered', function (): void {
        $this->collector = bootstrapCollector(static fn (): bool => true);

        bootstrapRaise(E_USER_DEPRECATED);
        // module.php files are loaded more than once in a boot
        bootstrapRaise(E_USER_DEPRECATED);

        expect($this->collector->takeDeprecations())->toBe([
            ['level' => E_USER_DEPRECATED, 'message' => 'Old API used', 'file' => '/app/module.php', 'line' => 3],
        ]);
    });

    it('does not collect a warning', function (): void {
        $this->collector = bootstrapCollector(static fn (): bool => true);

        bootstrapRaise(E_WARNING);
        bootstrapRaise(E_USER_WARNING);
        bootstrapRaise(E_USER_NOTICE);

        expect($this->collector->takeDeprecations())->toBeEmpty();
    });

    it('collects a deprecation that error_reporting masks', function (): void {
        $this->collector = bootstrapCollector(static fn (): bool => true);
        error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

        bootstrapRaise(E_DEPRECATED);

        expect($this->collector->takeDeprecations())->toHaveCount(1);
    });

    it('does not collect a deprecation suppressed with @', function (): void {
        $this->collector = bootstrapCollector(static fn (): bool => true);
        // Inside an error handler, @ leaves only the fatal levels in error_reporting()
        error_reporting(E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR);

        bootstrapRaise(E_USER_DEPRECATED);

        expect($this->collector->takeDeprecations())->toBeEmpty();
    });

    it('passes every error on to the error handler that was active before it', function (): void {
        $received = [];
        $previous = static function (int $level, string $message, string $file, int $line) use (&$received): ?bool {
            $received[] = [$level, $message, $file, $line];

            // PHP treats only false as "not handled"
            return $level === E_WARNING ? false : null;
        };
        $this->collector = bootstrapCollector($previous);

        $warning = bootstrapRaise(E_WARNING);
        $deprecation = bootstrapRaise(E_USER_DEPRECATED);
        error_reporting(E_ALL & ~E_DEPRECATED);
        $masked = bootstrapRaise(E_DEPRECATED);
        error_reporting(E_ERROR);
        $suppressed = bootstrapRaise(E_USER_NOTICE);

        expect($received)->toBe([
            [E_WARNING, 'Old API used', '/app/module.php', 3],
            [E_USER_DEPRECATED, 'Old API used', '/app/module.php', 3],
            [E_DEPRECATED, 'Old API used', '/app/module.php', 3],
            [E_USER_NOTICE, 'Old API used', '/app/module.php', 3],
        ])
            ->and([$warning, $deprecation, $masked, $suppressed])->toBe([false, true, true, true]);
    });

    it('leaves an error to PHP when no error handler was active before it', function (): void {
        $this->collector = bootstrapCollector(null);

        $handled = bootstrapRaise(E_USER_DEPRECATED);

        expect($handled)->toBeFalse()
            ->and($this->collector->takeDeprecations())->toHaveCount(1);
    });

    it('empties the list when the deprecations are taken', function (): void {
        $this->collector = bootstrapCollector(static fn (): bool => true);
        bootstrapRaise(E_USER_DEPRECATED);
        // The errors module unregisters first and takes the list after
        $this->collector->unregister();

        $first = $this->collector->takeDeprecations();
        $second = $this->collector->takeDeprecations();

        expect($first)->toHaveCount(1)
            ->and($second)->toBeEmpty();
    });

    it('removes its error handler when it is unregistered', function (): void {
        $previous = static fn (): bool => true;
        $this->collector = bootstrapCollector($previous);

        $this->collector->unregister();
        // Application::initialize() unregisters again at the end of boot
        $this->collector->unregister();

        expect(get_error_handler())->toBe($previous);
    });

    it('removes its error handler when another exception handler sits on top of its own', function (): void {
        $previous = static fn (): bool => true;
        $this->collector = bootstrapCollector($previous);
        set_exception_handler(static function (Throwable $throwable): void {});

        try {
            $this->collector->unregister();
            $active = get_error_handler();
        } finally {
            // The other handler, then the bootstrap one underneath it
            restore_exception_handler();
            restore_exception_handler();
        }

        expect($active)->toBe($previous);
    });

    it(
        'leaves an error handler installed on top of it and stops collecting when it is unregistered',
        function (): void {
            $received = 0;
            $previous = static function () use (&$received): bool {
                $received++;

                return true;
            };
            $other = static fn (): bool => true;
            $this->collector = bootstrapCollector($previous);
            set_error_handler($other);

            $this->collector->unregister();
            $active = get_error_handler();
            // Pop the other handler to reach the collector underneath it
            restore_error_handler();
            bootstrapRaise(E_USER_DEPRECATED);

            expect($active)->toBe($other)
                ->and($received)->toBe(1)
                ->and($this->collector->takeDeprecations())->toBeEmpty();
        },
    );
});
