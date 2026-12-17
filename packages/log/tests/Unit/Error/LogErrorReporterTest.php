<?php

declare(strict_types=1);

use Marko\Core\Container\Container;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Container\PreferenceRegistry;
use Marko\Core\Error\LoggedExceptions;
use Marko\Core\Path\ProjectPaths;
use Marko\Errors\ErrorReport;
use Marko\Errors\RequestContext;
use Marko\Errors\Severity;
use Marko\Log\Config\LogConfig;
use Marko\Log\Contracts\LoggerInterface;
use Marko\Log\Contracts\LogHandlerInterface;
use Marko\Log\Error\LogErrorReporter;
use Marko\Log\Exceptions\LogWriteException;
use Marko\Log\Formatter\ContextRedactor;
use Marko\Log\Formatter\JsonFormatter;
use Marko\Log\Formatter\LineFormatter;
use Marko\Log\Logger;
use Marko\Log\LogLevel;
use Marko\Log\LogRecord;
use Marko\Log\Tests\Fixtures\RecordingHandler;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;

/**
 * @param array<string, mixed> $config
 * @return array{reporter: LogErrorReporter, loggedExceptions: LoggedExceptions}
 */
function logErrorReporter(
    LogHandlerInterface $handler,
    array $config = [],
): array {
    $container = new Container(new PreferenceRegistry());
    $container->instance(ContainerInterface::class, $container);
    $container->instance(LoggerInterface::class, new Logger(
        handlers: [$handler],
        channel: 'app',
        minimumLevel: LogLevel::Debug,
        clock: new FakeClock(),
    ));
    $loggedExceptions = new LoggedExceptions();

    return [
        'reporter' => new LogErrorReporter(
            $container,
            new LogConfig(new FakeConfigRepository($config), new ProjectPaths('/project')),
            $loggedExceptions,
        ),
        'loggedExceptions' => $loggedExceptions,
    ];
}

function logErrorReport(
    Throwable $exception,
): ErrorReport {
    return ErrorReport::fromThrowable(
        $exception,
        Severity::Error,
        new DateTimeImmutable('2026-01-21 09:30:15'),
        new RequestContext('POST', '/orders/42', 'OrderController::store'),
    );
}

it('logs an exception as an error with its request', function (): void {
    $handler = new RecordingHandler();
    $exception = new RuntimeException('Payment gateway down');
    ['reporter' => $reporter] = logErrorReporter($handler);

    $reporter->report(logErrorReport($exception));

    expect($handler->records)->toHaveCount(1)
        ->and($handler->records[0]->level)->toBe(LogLevel::Error)
        ->and($handler->records[0]->message)->toBe('RuntimeException: Payment gateway down')
        ->and($handler->records[0]->context['exception'])->toBe($exception)
        ->and($handler->records[0]->context['request'])->toBe([
            'method' => 'POST',
            'path' => '/orders/42',
            'route' => 'OrderController::store',
        ]);
});

it('marks the exception as logged', function (): void {
    $exception = new RuntimeException('Payment gateway down');
    ['reporter' => $reporter, 'loggedExceptions' => $loggedExceptions] = logErrorReporter(new RecordingHandler());

    $reporter->report(logErrorReport($exception));

    expect($loggedExceptions->has($exception))->toBeTrue();

    $failingHandler = new class () implements LogHandlerInterface
    {
        public function handle(
            LogRecord $record,
        ): void {
            throw LogWriteException::forStream('php://stderr', 'closed pipe');
        }
    };
    $unwritten = new RuntimeException('Not written');
    ['reporter' => $failingReporter, 'loggedExceptions' => $unwrittenLog] = logErrorReporter($failingHandler);

    expect(fn () => $failingReporter->report(logErrorReport($unwritten)))->toThrow(LogWriteException::class)
        ->and($unwrittenLog->has($unwritten))->toBeFalse();
});

it('declines when unhandled_exceptions is off', function (): void {
    $container = $this->createMock(ContainerInterface::class);
    $container->expects($this->never())->method('get');
    $reporter = new LogErrorReporter(
        $container,
        new LogConfig(
            new FakeConfigRepository(['log.unhandled_exceptions' => false]),
            new ProjectPaths('/project'),
        ),
        new LoggedExceptions(),
    );

    expect($reporter->shouldReport(logErrorReport(new RuntimeException('Boom'))))->toBeFalse();
});

it('declines an exception that is already logged', function (): void {
    $logged = new RuntimeException('Already written');
    $fresh = new RuntimeException('Not yet written');
    ['reporter' => $reporter, 'loggedExceptions' => $loggedExceptions] = logErrorReporter(
        new RecordingHandler(),
        [
            'log.unhandled_exceptions' => true,
            'log.level' => 'debug',
        ],
    );
    $loggedExceptions->add($logged);

    expect($reporter->shouldReport(logErrorReport($logged)))->toBeFalse()
        ->and($reporter->shouldReport(logErrorReport($fresh)))->toBeTrue();
});

it('keeps braces in an exception message', function (): void {
    $handler = new RecordingHandler();
    ['reporter' => $reporter] = logErrorReporter($handler);

    $reporter->report(logErrorReport(new RuntimeException('Bad {exception} {request} {path}')));

    $line = new LineFormatter()->format($handler->records[0]);
    $json = json_decode(new JsonFormatter()->format($handler->records[0]), true, flags: JSON_THROW_ON_ERROR);

    expect($line)->toContain('RuntimeException: Bad {exception} {request} {path}')
        ->and($json['message'])->toBe('RuntimeException: Bad {exception} {request} {path}');
});

it('redacts the request context and keeps the previous exception', function (): void {
    $handler = new RecordingHandler();
    ['reporter' => $reporter] = logErrorReporter($handler);
    $exception = new RuntimeException('Outer failure', 0, new LogicException('Inner cause'));

    $reporter->report(logErrorReport($exception));

    $json = json_decode(
        new JsonFormatter(['path'])->format($handler->records[0]),
        true,
        flags: JSON_THROW_ON_ERROR,
    );

    expect($json['context']['request'])->toBe([
        'method' => 'POST',
        'path' => ContextRedactor::REDACTED,
        'route' => 'OrderController::store',
    ])
        ->and($json['context']['exception']['message'])->toBe('Outer failure')
        ->and($json['context']['exception']['previous']['class'])->toBe(LogicException::class)
        ->and($json['context']['exception']['previous']['message'])->toBe('Inner cause');
});

it('declines when the log level drops errors', function (): void {
    ['reporter' => $reporter] = logErrorReporter(
        new RecordingHandler(),
        [
            'log.unhandled_exceptions' => true,
            'log.level' => 'critical',
        ],
    );

    expect($reporter->shouldReport(logErrorReport(new RuntimeException('Boom'))))->toBeFalse();
});
