<?php

declare(strict_types=1);

use Marko\Core\Environment\AppEnvironment;
use Marko\Core\Error\BootstrapErrorHandler;
use Marko\Core\Exceptions\MarkoException;
use Marko\Core\Exceptions\UnencodableValueException;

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

describe('BootstrapErrorHandler', function (): void {
    beforeEach(function (): void {
        $this->originalServer = [];

        foreach (BOOTSTRAP_HANDLER_NEGOTIATION_KEYS as $key) {
            $this->originalServer[$key] = $_SERVER[$key] ?? null;
            unset($_SERVER[$key]);
        }

        $this->originalDisplayErrors = ini_get('display_errors');
    });

    afterEach(function (): void {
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
        'message' => [new MarkoException(message: "bad \xB1 byte")],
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

    it('shows the escaped exception message in development', function (): void {
        $handler = new BootstrapErrorHandler(new AppEnvironment(['APP_ENV' => 'development']));

        $output = bootstrapHandlerRender($handler, new RuntimeException('<script>x</script>'));

        expect($output)->toContain('RuntimeException: &lt;script&gt;x&lt;/script&gt;')
            ->and($output)->not->toContain('<script>');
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

    it('escapes the context and suggestion in development', function (): void {
        $handler = new BootstrapErrorHandler(new AppEnvironment(['APP_ENV' => 'local']));

        $output = bootstrapHandlerRender(
            $handler,
            new MarkoException(
                message: 'The message',
                context: '<b>"ctx"</b>',
                suggestion: "<script>it's</script>\nsecond line",
            ),
        );

        expect($output)->toBe(
            "Server Error: Marko\\Core\\Exceptions\\MarkoException: The message\n"
            . "Context: &lt;b&gt;&quot;ctx&quot;&lt;/b&gt;\n"
            . "Suggestion: &lt;script&gt;it&#039;s&lt;/script&gt;\nsecond line\n",
        );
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
        $neither = bootstrapHandlerRender($handler, new MarkoException(message: 'The message'));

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
        $jsonNeither = bootstrapHandlerRender($handler, new MarkoException(message: 'The message'));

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

    it('never shows the context or suggestion outside development', function (): void {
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
});
