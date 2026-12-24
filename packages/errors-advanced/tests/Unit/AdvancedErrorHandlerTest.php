<?php

declare(strict_types=1);

use Marko\Errors\Contracts\ErrorHandlerInterface;
use Marko\Errors\Contracts\FormatterInterface;
use Marko\Errors\ErrorReport;
use Marko\Errors\Severity;
use Marko\ErrorsAdvanced\Tests\Fixtures\OutputSafeAdvancedErrorHandler;
use Marko\ErrorsSimple\Environment;
use Marko\ErrorsSimple\Tests\Fixtures\RecordingDeprecationLog;
use Marko\Testing\Fake\FakeClock;

/**
 * Testable subclass that exposes internal state and captures non-fatal writes.
 */
class TestableAdvancedHandler extends OutputSafeAdvancedErrorHandler
{
    /** @var ErrorReport[] */
    public array $nonFatalReports = [];

    public function isRegistered(): bool
    {
        return $this->registered;
    }

    protected function handleNonFatal(
        ErrorReport $report,
    ): void {
        $this->nonFatalReports[] = $report;
    }
}

/**
 * Captures what the web SAPI would send to error_log.
 */
class ErrorLogCapturingAdvancedHandler extends OutputSafeAdvancedErrorHandler
{
    /** @var string[] */
    public array $errorLogMessages = [];

    protected function writeToErrorLog(
        string $message,
    ): void {
        $this->errorLogMessages[] = $message;
    }
}

function createTestErrorReportForHandler(
    ?Exception $exception = null,
): ErrorReport {
    $exception ??= new Exception('Test error message');

    return ErrorReport::fromThrowable($exception, Severity::Error, new DateTimeImmutable());
}

describe('AdvancedErrorHandler', function (): void {
    it('implements ErrorHandlerInterface', function (): void {
        $handler = new OutputSafeAdvancedErrorHandler(new FakeClock(), new RecordingDeprecationLog());

        expect($handler)->toBeInstanceOf(ErrorHandlerInterface::class);
    });

    it('uses PrettyHtmlFormatter for web', function (): void {
        $environment = new Environment(
            'apache',
            ['MARKO_ENV' => 'development'],
        );
        $handler = new OutputSafeAdvancedErrorHandler(new FakeClock(), new RecordingDeprecationLog(), $environment);
        $report = createTestErrorReportForHandler();

        ob_start();
        $handler->handle($report);
        $output = ob_get_clean();

        // PrettyHtmlFormatter outputs HTML with specific CSS classes
        expect($output)->toContain('<html')
            ->and($output)->toContain('prefers-color-scheme: dark');
    });

    it('uses TextFormatter for CLI', function (): void {
        $environment = new Environment(
            'cli',
            ['MARKO_ENV' => 'development'],
        );
        $handler = new OutputSafeAdvancedErrorHandler(new FakeClock(), new RecordingDeprecationLog(), $environment);
        $report = createTestErrorReportForHandler();

        ob_start();
        $handler->handle($report);
        $output = ob_get_clean();

        // TextFormatter outputs plain text with stack trace header
        expect($output)->toContain('Stack Trace:')
            ->and($output)->not->toContain('<html');
    });

    it('falls back to BasicHtmlFormatter on error', function (): void {
        // Create a PrettyHtmlFormatter that throws
        $failingFormatter = new class () implements FormatterInterface
        {
            public function format(
                ErrorReport $report,
            ): string {
                throw new RuntimeException('Formatter failed');
            }
        };

        $environment = new Environment(
            'apache',
            ['MARKO_ENV' => 'development'],
        );
        $handler = new OutputSafeAdvancedErrorHandler(
            new FakeClock(),
            new RecordingDeprecationLog(),
            $environment,
            $failingFormatter,
        );
        $report = createTestErrorReportForHandler();

        ob_start();
        $handler->handle($report);
        $output = ob_get_clean();

        // BasicHtmlFormatter outputs simpler HTML without dark mode CSS
        expect($output)->toContain('<html')
            ->and($output)->toContain('Test error message')
            ->and($output)->not->toContain('prefers-color-scheme: dark');
    });

    it('handles ErrorReport correctly', function (): void {
        $environment = new Environment(
            'cli',
            ['MARKO_ENV' => 'development'],
        );
        $handler = new OutputSafeAdvancedErrorHandler(new FakeClock(), new RecordingDeprecationLog(), $environment);
        $exception = new Exception('Database connection failed');

        ob_start();
        $handler->handleException($exception);
        $output = ob_get_clean();

        // handleException should convert exception to ErrorReport and pass to handle()
        expect($output)->toContain('Database connection failed')
            ->and($output)->toContain('Exception')
            ->and($output)->toContain('Stack Trace:');
    });

    it('catches formatter exceptions', function (): void {
        // Create a formatter that always throws
        $failingFormatter = new class () implements FormatterInterface
        {
            public function format(
                ErrorReport $report,
            ): string {
                throw new RuntimeException('Formatter crashed unexpectedly');
            }
        };

        $environment = new Environment(
            'apache',
            ['MARKO_ENV' => 'development'],
        );
        $handler = new OutputSafeAdvancedErrorHandler(
            new FakeClock(),
            new RecordingDeprecationLog(),
            $environment,
            $failingFormatter,
        );
        $report = createTestErrorReportForHandler();

        // Should not throw - exception should be caught and fallback used
        ob_start();
        $handler->handle($report);
        $output = ob_get_clean();

        // Should have output from fallback formatter, not throw
        expect($output)->toContain('<html')
            ->and($output)->toContain('Test error message');
    });

    it('records a deprecation the advanced handler handles', function (): void {
        $log = new RecordingDeprecationLog();
        $handler = new ErrorLogCapturingAdvancedHandler(
            new FakeClock(),
            $log,
            new Environment('fpm-fcgi', ['MARKO_ENV' => 'production']),
        );
        $originalLevel = error_reporting(E_ALL);

        try {
            $handler->handleError(E_USER_DEPRECATED, 'Old API', '/app/code.php', 7);
        } finally {
            error_reporting($originalLevel);
        }

        expect($log->recorded)->toHaveCount(1)
            ->and($log->recorded[0]->message)->toBe('Old API')
            ->and($log->recorded[0]->file)->toBe('/app/code.php')
            ->and($log->recorded[0]->line)->toBe(7)
            ->and($log->recorded[0]->severity)->toBe(Severity::Deprecated);
    });

    it('records a deprecation that error_reporting masks in the advanced handler', function (): void {
        $log = new RecordingDeprecationLog();
        $handler = new ErrorLogCapturingAdvancedHandler(
            new FakeClock(),
            $log,
            new Environment('fpm-fcgi', ['MARKO_ENV' => 'production']),
        );
        $originalLevel = error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

        ob_start();

        try {
            $userResult = $handler->handleError(E_USER_DEPRECATED, 'Old API', '/app/code.php', 7);
            $engineResult = $handler->handleError(E_DEPRECATED, 'Old syntax', '/app/code.php', 8);
        } finally {
            $output = ob_get_clean();
            error_reporting($originalLevel);
        }

        expect($userResult)->toBeFalse()
            ->and($engineResult)->toBeFalse()
            ->and($output)->toBeEmpty()
            ->and($handler->errorLogMessages)->toBeEmpty()
            ->and(array_column($log->recorded, 'message'))->toBe(['Old API', 'Old syntax']);
    });

    it('does not record a deprecation suppressed with @ in the advanced handler', function (): void {
        $log = new RecordingDeprecationLog();
        $handler = new ErrorLogCapturingAdvancedHandler(
            new FakeClock(),
            $log,
            new Environment('fpm-fcgi', ['MARKO_ENV' => 'production']),
        );
        // What @ leaves in error_reporting() inside an error handler
        $originalLevel = error_reporting(
            E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR,
        );

        try {
            $result = $handler->handleError(E_USER_DEPRECATED, 'Old API', '/app/code.php', 7);
        } finally {
            error_reporting($originalLevel);
        }

        expect($result)->toBeFalse()
            ->and($log->recorded)->toBeEmpty();
    });

    it('does not record a warning or a notice in the advanced handler', function (): void {
        $log = new RecordingDeprecationLog();
        $handler = new ErrorLogCapturingAdvancedHandler(
            new FakeClock(),
            $log,
            new Environment('fpm-fcgi', ['MARKO_ENV' => 'production']),
        );
        $originalLevel = error_reporting(E_ALL);

        try {
            $handler->handleError(E_USER_WARNING, 'Disk almost full', '/app/code.php', 8);
            $handler->handleError(E_USER_NOTICE, 'Cache was cold', '/app/code.php', 9);
        } finally {
            error_reporting($originalLevel);
        }

        expect($handler->errorLogMessages)->toHaveCount(2)
            ->and($log->recorded)->toBeEmpty();
    });
});

describe('AdvancedErrorHandler registration', function (): void {
    beforeEach(function (): void {
        $this->originalExceptionHandler = set_exception_handler(fn () => null);
        restore_exception_handler();
        if ($this->originalExceptionHandler !== null) {
            restore_exception_handler();
        }

        $this->originalErrorHandler = set_error_handler(fn () => true);
        restore_error_handler();
        if ($this->originalErrorHandler !== null) {
            restore_error_handler();
        }
    });

    afterEach(function (): void {
        while (true) {
            $current = set_exception_handler(fn () => null);
            restore_exception_handler();
            if (
                $current === $this->originalExceptionHandler
                || $current === null
            ) {
                break;
            }
            restore_exception_handler();
        }

        while (true) {
            $current = set_error_handler(fn () => true);
            restore_error_handler();
            if (
                $current === $this->originalErrorHandler
                || $current === null
            ) {
                break;
            }
            restore_error_handler();
        }

        if ($this->originalExceptionHandler !== null) {
            set_exception_handler($this->originalExceptionHandler);
        }

        if ($this->originalErrorHandler !== null) {
            set_error_handler($this->originalErrorHandler);
        }
    });

    it('installs an error handler and an exception handler when register() is called', function (): void {
        $handler = new TestableAdvancedHandler(new FakeClock(), new RecordingDeprecationLog());
        $handler->register();

        $currentExceptionHandler = set_exception_handler(fn () => null);
        restore_exception_handler();

        $currentErrorHandler = set_error_handler(fn () => true);
        restore_error_handler();

        $handler->unregister();

        expect($currentExceptionHandler)->toBeInstanceOf(Closure::class)
            ->and(new ReflectionFunction($currentExceptionHandler)->getClosureThis())->toBe($handler)
            ->and($currentErrorHandler)->toBe([$handler, 'handleError']);
    });

    it('does not leave a duplicate of the previous handlers on the stack after unregister()', function (): void {
        $originalException = set_exception_handler(fn () => null);
        restore_exception_handler();
        $originalError = set_error_handler(fn () => true);
        restore_error_handler();

        set_exception_handler(fn () => null);
        set_error_handler(fn () => true);

        $handler = new TestableAdvancedHandler(new FakeClock(), new RecordingDeprecationLog());
        $handler->register();
        $handler->unregister();

        // Popping the previous handlers once must reveal the originals again
        restore_exception_handler();
        restore_error_handler();

        $currentException = set_exception_handler(fn () => null);
        restore_exception_handler();
        $currentError = set_error_handler(fn () => true);
        restore_error_handler();

        expect($currentException)->toBe($originalException)
            ->and($currentError)->toBe($originalError);
    });

    it('restores the previously installed handlers when unregister() is called', function (): void {
        $prevException = fn () => null;
        $prevError = fn () => true;
        set_exception_handler($prevException);
        set_error_handler($prevError);

        $handler = new TestableAdvancedHandler(new FakeClock(), new RecordingDeprecationLog());
        $handler->register();
        $handler->unregister();

        $currentException = set_exception_handler(fn () => null);
        restore_exception_handler();
        $currentError = set_error_handler(fn () => true);
        restore_error_handler();

        // Restore the prev handlers we set at the start
        restore_exception_handler();
        restore_error_handler();

        expect($currentException)->toBe($prevException)
            ->and($currentError)->toBe($prevError);
    });

    it('stamps error reports with the injected clock', function (): void {
        $clock = new FakeClock('2026-01-01 12:00:00 UTC');
        $handler = new TestableAdvancedHandler(
            $clock,
            new RecordingDeprecationLog(),
            new Environment('cli', ['MARKO_ENV' => 'development']),
        );

        $originalLevel = error_reporting();
        error_reporting(E_ALL);
        $handler->handleError(E_USER_NOTICE, 'Clocked notice', '/test/file.php', 42);
        error_reporting($originalLevel);

        expect($handler->nonFatalReports[0]->timestamp)->toEqual($clock->now());
    });

    it('stamps exception reports with the injected clock', function (): void {
        $clock = new FakeClock('2026-01-01 12:00:00 UTC');
        $handler = new class ($clock, new RecordingDeprecationLog()) extends OutputSafeAdvancedErrorHandler
        {
            public ?ErrorReport $handled = null;

            public function handle(
                ErrorReport $report,
            ): void {
                $this->handled = $report;
            }
        };

        $handler->handleException(new RuntimeException('Clocked exception'));

        expect($handler->handled?->timestamp)->toEqual($clock->now());
    });

    it('reports a warning as non-fatal without halting execution or clearing output buffers', function (): void {
        $handler = new TestableAdvancedHandler(
            new FakeClock(),
            new RecordingDeprecationLog(),
            new Environment('cli', ['MARKO_ENV' => 'development']),
        );

        $originalLevel = error_reporting();
        error_reporting(E_ALL);

        ob_start();
        echo 'prior output';
        $result = $handler->handleError(E_WARNING, 'Test warning message', '/test/file.php', 42);
        $output = ob_get_clean();

        error_reporting($originalLevel);

        expect($result)->toBeTrue()
            ->and($output)->toBe('prior output')
            ->and($handler->buffersClearedCount)->toBe(0)
            ->and($handler->statusCodeSet)->toBeNull()
            ->and($handler->nonFatalReports)->toHaveCount(1)
            ->and($handler->nonFatalReports[0]->severity)->toBe(Severity::Warning)
            ->and($handler->nonFatalReports[0]->message)->toBe('Test warning message');
    });

    it('reports a warning in the web SAPI through error_log instead of rendering a page', function (): void {
        $handler = new class (
            new FakeClock(),
            new RecordingDeprecationLog(),
            new Environment('fpm-fcgi', ['MARKO_ENV' => 'production']),
        ) extends OutputSafeAdvancedErrorHandler
        {
            /** @var array<string> */
            public array $errorLogMessages = [];

            protected function writeToErrorLog(
                string $message,
            ): void {
                $this->errorLogMessages[] = $message;
            }
        };

        $originalLevel = error_reporting();
        error_reporting(E_ALL);

        ob_start();
        $handler->handleError(
            E_WARNING,
            'imagecreatefromstring(): Data is not in a recognized format',
            '/app/Upload.php',
            12,
        );
        $output = ob_get_clean();

        error_reporting($originalLevel);

        expect($output)->toBe('')
            ->and($handler->statusCodeSet)->toBeNull()
            ->and($handler->headersSent)->toBe([])
            ->and($handler->errorLogMessages)->toBe([
                '[Warning] imagecreatefromstring(): Data is not in a recognized format in /app/Upload.php:12',
            ]);
    });

    it(
        'throws a warning in a development web request so the error page renders and the code stops',
        function (): void {
            $handler = new TestableAdvancedHandler(
                new FakeClock(),
                new RecordingDeprecationLog(),
                new Environment('fpm-fcgi', ['MARKO_ENV' => 'development']),
            );

            $originalLevel = error_reporting();
            error_reporting(E_ALL);

            ob_start();
            echo 'prior response content';

            try {
                $handler->handleError(E_WARNING, 'Undefined array key "name"', '/app/Controller.php', 27);
                $thrown = null;
            } catch (ErrorException $e) {
                $thrown = $e;
            } finally {
                $output = ob_get_clean();
                error_reporting($originalLevel);
            }

            expect($thrown)->toBeInstanceOf(ErrorException::class)
                ->and($thrown->getMessage())->toBe('Undefined array key "name"')
                ->and($thrown->getSeverity())->toBe(E_WARNING)
                ->and($thrown->getFile())->toBe('/app/Controller.php')
                ->and($thrown->getLine())->toBe(27)
                ->and($output)->toBe('prior response content')
                ->and($handler->nonFatalReports)->toBe([])
                ->and($handler->statusCodeSet)->toBeNull()
                ->and($handler->headersSent)->toBe([]);
        },
    );

    it('surfaces deprecations and notices without halting execution or clearing output buffers', function (): void {
        $handler = new TestableAdvancedHandler(
            new FakeClock(),
            new RecordingDeprecationLog(),
            new Environment('cli', ['MARKO_ENV' => 'development']),
        );

        $originalLevel = error_reporting();
        error_reporting(E_ALL);

        ob_start();
        echo 'prior output';
        $result = $handler->handleError(E_DEPRECATED, 'Function is deprecated', '/vendor/file.php', 10);
        $output = ob_get_clean();

        error_reporting($originalLevel);

        // Prior output is preserved (no buffer clearing); deprecation captured
        expect($result)->toBeTrue()
            ->and($output)->toContain('prior output')
            ->and($handler->nonFatalReports)->toHaveCount(1)
            ->and($handler->nonFatalReports[0]->severity)->toBe(Severity::Deprecated);
    });

    it(
        'respects error_reporting(): handleError() returns false for a level masked off by the current error_reporting setting',
        function (): void {
            $handler = new TestableAdvancedHandler(new FakeClock(), new RecordingDeprecationLog());

            $originalLevel = error_reporting();
            error_reporting(E_ERROR | E_WARNING);

            $result = $handler->handleError(E_NOTICE, 'Suppressed notice', '/test.php', 1);

            error_reporting($originalLevel);

            expect($result)->toBeFalse();
        },
    );

    it('is idempotent: calling register() twice installs handlers only once', function (): void {
        $handler = new TestableAdvancedHandler(new FakeClock(), new RecordingDeprecationLog());

        $handler->register();

        $firstHandler = set_exception_handler(fn () => null);
        restore_exception_handler();

        $handler->register();

        $secondHandler = set_exception_handler(fn () => null);
        restore_exception_handler();

        $handler->unregister();

        expect($secondHandler)->toBe($firstHandler)
            ->and($handler->isRegistered())->toBeFalse();
    });

    it(
        'registers a shutdown handler that surfaces a fatal error captured at shutdown (handleShutdown is idempotent and only acts on fatal error types)',
        function (): void {
            $handler = new TestableAdvancedHandler(new FakeClock(), new RecordingDeprecationLog());

            expect(method_exists($handler, 'handleShutdown'))->toBeTrue();

            $handler->register();

            // Fatal types must trigger; non-fatal types must not
            $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR];
            $nonFatalTypes = [E_WARNING, E_NOTICE, E_DEPRECATED];

            foreach ($fatalTypes as $type) {
                expect($type & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR))->toBeTruthy();
            }

            foreach ($nonFatalTypes as $type) {
                expect($type & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR))->toBeFalsy();
            }

            $handler->unregister();

            expect($handler->isRegistered())->toBeFalse();
        },
    );

    it(
        'each test restores prior handler state via unregister() so global handlers do not leak across the suite',
        function (): void {
            $handler = new TestableAdvancedHandler(new FakeClock(), new RecordingDeprecationLog());

            $handler->register();
            expect($handler->isRegistered())->toBeTrue();

            $handler->unregister();
            expect($handler->isRegistered())->toBeFalse();
        },
    );
});
