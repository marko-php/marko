<?php

declare(strict_types=1);

namespace Marko\Roadrunner\Tests\Worker;

use Marko\Core\Error\LoggedExceptions;
use Marko\Roadrunner\Http\Psr7RequestBridge;
use Marko\Roadrunner\Http\Psr7ResponseBridge;
use Marko\Roadrunner\Worker\WorkerLogger;
use Marko\Roadrunner\Worker\WorkerRequestHandler;
use Marko\Routing\Router;
use Nyholm\Psr7\ServerRequest;
use RuntimeException;

describe('WorkerRequestHandler logging once', function (): void {
    it('does not log an exception that is already logged', function (): void {
        $loggedExceptions = new LoggedExceptions();
        $exception = new RuntimeException('already in the app log');
        $matcher = new FakeRouteMatcher(function () use ($loggedExceptions, $exception): never {
            $loggedExceptions->add($exception);

            throw $exception;
        });
        $psr7Worker = new FakePsr7Worker([
            new ServerRequest('GET', 'https://example.test/boom'),
        ]);
        $psrLogger = new RecordingPsrLogger();
        $handler = new WorkerRequestHandler(
            $psr7Worker,
            new Router($matcher, new NullContainer()),
            new Psr7RequestBridge(),
            new Psr7ResponseBridge(),
            new WorkerLogger($psrLogger),
            new NullContainer(),
            loggedExceptions: $loggedExceptions,
        );

        $handler->run();

        expect($psrLogger->messages)->toBeEmpty()
            ->and($psr7Worker->responses)->toHaveCount(1)
            ->and($psr7Worker->responses[0]->getStatusCode())->toBe(500);
    });

    it('logs an exception that nothing has logged', function (): void {
        $matcher = new FakeRouteMatcher(function (): never {
            throw new RuntimeException('nobody logged this');
        });
        $psr7Worker = new FakePsr7Worker([
            new ServerRequest('GET', 'https://example.test/boom'),
        ]);
        $psrLogger = new RecordingPsrLogger();
        $handler = new WorkerRequestHandler(
            $psr7Worker,
            new Router($matcher, new NullContainer()),
            new Psr7RequestBridge(),
            new Psr7ResponseBridge(),
            new WorkerLogger($psrLogger),
            new NullContainer(),
        );

        $handler->run();

        expect($psrLogger->messages)->toHaveCount(1)
            ->and($psrLogger->messages[0])->toContain('nobody logged this')
            ->and($psr7Worker->responses[0]->getStatusCode())->toBe(500);
    });
});
