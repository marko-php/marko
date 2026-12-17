<?php

declare(strict_types=1);

namespace Marko\Routing\Tests\Http\UnhandledExceptionHandler;

use Closure;
use Marko\Clock\SystemClock;
use Marko\Core\Container\Container;
use Marko\Errors\Contracts\ErrorReporterInterface;
use Marko\Errors\ErrorReport;
use Marko\Routing\Exceptions\ErrorReporterException;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\UnhandledExceptionHandler;
use Marko\Routing\RoutingConfig;
use Marko\Testing\Fake\FakeConfigRepository;
use RuntimeException;
use Throwable;

class StubReporter implements ErrorReporterInterface
{
    /** @var list<ErrorReport> */
    public array $reported = [];

    public int $asked = 0;

    public function __construct(
        private readonly bool $accepts = true,
    ) {}

    public function report(
        ErrorReport $report,
    ): void {
        $this->reported[] = $report;
    }

    public function shouldReport(
        ErrorReport $report,
    ): bool {
        $this->asked++;

        return $this->accepts;
    }
}

class ThrowingReporter implements ErrorReporterInterface
{
    public function report(
        ErrorReport $report,
    ): void {
        throw new RuntimeException('reporter service is down');
    }

    public function shouldReport(
        ErrorReport $report,
    ): bool {
        return true;
    }
}

class NotAReporter {}

/** @noinspection PhpMissingParentConstructorInspection - Test stub intentionally skips parent */
class FailingConstructorReporter extends StubReporter
{
    /** @noinspection PhpMissingParentConstructorInspection */
    public function __construct()
    {
        throw new RuntimeException('reporter service is unreachable');
    }
}

interface UnboundDependency {}

class UnwireableReporter implements ErrorReporterInterface
{
    public function __construct(
        private readonly UnboundDependency $dependency,
    ) {}

    public function report(
        ErrorReport $report,
    ): void {
        unset($this->dependency);
    }

    public function shouldReport(
        ErrorReport $report,
    ): bool {
        return true;
    }
}

class HandlerWithoutErrorsPackage extends UnhandledExceptionHandler
{
    protected function errorsPackageInstalled(): bool
    {
        return false;
    }
}

class FirstStubReporter extends StubReporter {}

class SecondStubReporter extends StubReporter {}

/**
 * A handler wired as the container wires it, with the given classes in routing.error_reporters.
 *
 * @param array<mixed>|string $reporters a string is a mistaken setting, an int entry a mistaken class name
 * @param class-string<UnhandledExceptionHandler> $handlerClass
 */
function unhandledHandler(
    array|string $reporters,
    Container $container = new Container(),
    string $handlerClass = UnhandledExceptionHandler::class,
): UnhandledExceptionHandler {
    return new $handlerClass(
        $container,
        new RoutingConfig(new FakeConfigRepository(['routing.error_reporters' => $reporters])),
        new SystemClock(),
    );
}

/**
 * Run the callback with error_log() pointed at a fresh file and return what was logged.
 */
function unhandledErrorLog(
    Closure $callback,
): string {
    $directory = sys_get_temp_dir() . '/unhandled-handler-log-' . bin2hex(random_bytes(8));
    mkdir($directory);
    $file = $directory . '/error.log';
    $previous = ini_set('error_log', $file);

    try {
        $callback();
    } finally {
        ini_set('error_log', $previous === false ? '' : $previous);
    }

    $log = is_file($file) ? (string) file_get_contents($file) : '';

    if (is_file($file)) {
        unlink($file);
    }

    rmdir($directory);

    return $log;
}

/**
 * What report() throws for the exception, or null when it throws nothing.
 */
function unhandledReportFailure(
    UnhandledExceptionHandler $handler,
    Throwable $original,
): ?Throwable {
    try {
        $handler->report($original, unhandledRequest());
    } catch (Throwable $failure) {
        return $failure;
    }

    return null;
}

function unhandledRequest(): Request
{
    return new Request(server: [
        'REQUEST_METHOD' => 'GET',
        'REQUEST_URI' => '/boom',
    ]);
}

describe('UnhandledExceptionHandler', function (): void {
    it('does not call a reporter that declines the report', function (): void {
        $declining = new FirstStubReporter(accepts: false);
        $accepting = new SecondStubReporter();
        $container = new Container();
        $container->instance(FirstStubReporter::class, $declining);
        $container->instance(SecondStubReporter::class, $accepting);

        unhandledHandler([FirstStubReporter::class, SecondStubReporter::class], $container)
            ->report(new RuntimeException('boom'), unhandledRequest());

        expect($declining->asked)->toBe(1)
            ->and($declining->reported)->toBeEmpty()
            ->and($accepting->reported)->toHaveCount(1);
    });

    it('logs a reporter that fails, runs the next one and keeps the original exception', function (): void {
        $next = new SecondStubReporter();
        $container = new Container();
        $container->instance(ThrowingReporter::class, new ThrowingReporter());
        $container->instance(SecondStubReporter::class, $next);

        $log = unhandledErrorLog(function () use ($container): void {
            unhandledHandler([ThrowingReporter::class, SecondStubReporter::class], $container)
                ->report(new RuntimeException('boom'), unhandledRequest());
        });

        expect($next->reported)->toHaveCount(1)
            ->and($log)->toContain(ThrowingReporter::class)
            ->and($log)->toContain('reporter service is down')
            ->and($log)->toContain('boom');
    });

    it('throws for a configured reporter that does not exist, after running the others', function (): void {
        $next = new SecondStubReporter();
        $container = new Container();
        $container->instance(SecondStubReporter::class, $next);
        $original = new RuntimeException('boom');

        /** @var ErrorReporterException $failure */
        $failure = unhandledReportFailure(
            unhandledHandler(['Acme\\Missing\\Reporter',SecondStubReporter::class], $container),
            $original,
        );

        expect($failure)->toBeInstanceOf(ErrorReporterException::class)
            ->and($failure->getMessage())->toContain('Acme\\Missing\\Reporter')
            ->and($failure->getContext())->not->toBeEmpty()
            ->and($failure->getSuggestion())->not->toBeEmpty()
            ->and($failure->getPrevious())->toBe($original)
            ->and($next->reported)->toHaveCount(1);
    });

    it('throws for a configured class that is not a reporter', function (): void {
        $original = new RuntimeException('boom');

        $failure = unhandledReportFailure(unhandledHandler([NotAReporter::class]), $original);

        expect($failure)->toBeInstanceOf(ErrorReporterException::class)
            ->and($failure->getMessage())->toContain(NotAReporter::class)
            ->and($failure->getMessage())->toContain(ErrorReporterInterface::class)
            ->and($failure->getPrevious())->toBe($original);
    });

    it('throws for a configured entry that is not a class name, after running the others', function (): void {
        $next = new SecondStubReporter();
        $container = new Container();
        $container->instance(SecondStubReporter::class, $next);
        $original = new RuntimeException('boom');

        $failure = unhandledReportFailure(unhandledHandler([42, SecondStubReporter::class], $container), $original);

        expect($failure)->toBeInstanceOf(ErrorReporterException::class)
            ->and($failure->getMessage())->toContain('int')
            ->and($failure->getPrevious())->toBe($original)
            ->and($next->reported)->toHaveCount(1);
    });

    it('throws for a configured reporter the container cannot wire, after running the others', function (): void {
        $next = new SecondStubReporter();
        $container = new Container();
        $container->instance(SecondStubReporter::class, $next);
        $original = new RuntimeException('boom');
        $failure = null;

        $log = unhandledErrorLog(function () use (&$failure, $container, $original): void {
            $failure = unhandledReportFailure(
                unhandledHandler([UnwireableReporter::class, SecondStubReporter::class], $container),
                $original,
            );
        });

        /** @var ErrorReporterException $failure */
        expect($failure)->toBeInstanceOf(ErrorReporterException::class)
            ->and($failure->getMessage())->toContain(UnwireableReporter::class)
            ->and($failure->getContext())->toContain(UnboundDependency::class)
            ->and($failure->getPrevious())->toBe($original)
            ->and($next->reported)->toHaveCount(1)
            ->and($log)->toContain(UnwireableReporter::class)
            ->and($log)->toContain(UnboundDependency::class);
    });

    it(
        'logs a reporter whose constructor fails, runs the next one and keeps the original exception',
        function (): void {
            $next = new SecondStubReporter();
            $container = new Container();
            $container->instance(SecondStubReporter::class, $next);
            $failure = null;

            $log = unhandledErrorLog(function () use (&$failure, $container): void {
                $failure = unhandledReportFailure(
                    unhandledHandler([FailingConstructorReporter::class, SecondStubReporter::class], $container),
                    new RuntimeException('boom'),
                );
            });

            expect($failure)->toBeNull()
                ->and($next->reported)->toHaveCount(1)
                ->and($log)->toContain(FailingConstructorReporter::class)
                ->and($log)->toContain('reporter service is unreachable')
                ->and($log)->toContain('boom');
        },
    );

    it('throws when the list of reporters is not an array', function (): void {
        $original = new RuntimeException('boom');

        /** @var ErrorReporterException $failure */
        $failure = unhandledReportFailure(unhandledHandler(FirstStubReporter::class), $original);

        expect($failure)->toBeInstanceOf(ErrorReporterException::class)
            ->and($failure->getMessage())->toContain('routing.error_reporters')
            ->and($failure->getContext())->toContain('is not an array')
            ->and($failure->getPrevious())->toBe($original);
    });

    it('throws when marko/errors is not installed', function (): void {
        $reporter = new FirstStubReporter();
        $container = new Container();
        $container->instance(FirstStubReporter::class, $reporter);
        $original = new RuntimeException('boom');

        /** @var ErrorReporterException $failure */
        $failure = unhandledReportFailure(
            unhandledHandler([FirstStubReporter::class], $container, HandlerWithoutErrorsPackage::class),
            $original,
        );

        expect($failure)->toBeInstanceOf(ErrorReporterException::class)
            ->and($failure->getSuggestion())->toContain('composer require marko/errors')
            ->and($failure->getPrevious())->toBe($original)
            ->and($reporter->asked)->toBe(0);
    });

    it('reports without a route when no route matched', function (): void {
        $reporter = new FirstStubReporter();
        $container = new Container();
        $container->instance(FirstStubReporter::class, $reporter);

        unhandledHandler([FirstStubReporter::class], $container)
            ->report(new RuntimeException('boom'), unhandledRequest());

        expect($reporter->reported[0]->request?->method)->toBe('GET')
            ->and($reporter->reported[0]->request?->path)->toBe('/boom')
            ->and($reporter->reported[0]->request?->route)->toBeNull();
    });

    it('does nothing when marko/errors is not installed and no reporter is configured', function (): void {
        $failure = unhandledReportFailure(
            unhandledHandler([], handlerClass: HandlerWithoutErrorsPackage::class),
            new RuntimeException('boom'),
        );

        expect($failure)->toBeNull();
    });
});
