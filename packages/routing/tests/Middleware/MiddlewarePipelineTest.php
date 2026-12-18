<?php

declare(strict_types=1);

use Marko\Core\Container\ContainerInterface;
use Marko\Core\Error\LoggedExceptions;
use Marko\Core\Exceptions\HttpExceptionInterface;
use Marko\Routing\Exceptions\ErrorReporterException;
use Marko\Routing\Exceptions\HttpException;
use Marko\Routing\Http\ExceptionRenderer;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;
use Marko\Routing\Http\UnhandledExceptionHandlerInterface;
use Marko\Routing\Middleware\MiddlewareInterface;
use Marko\Routing\Middleware\MiddlewarePipeline;
use PHPUnit\Framework\MockObject\Stub;

/**
 * A middleware that runs the given closure with the request and the next step.
 *
 * @param Closure(Request, callable): Response $callback
 */
function callbackMiddleware(
    Closure $callback,
): MiddlewareInterface {
    return new readonly class ($callback) implements MiddlewareInterface
    {
        public function __construct(
            private Closure $callback,
        ) {}

        public function handle(
            Request $request,
            callable $next,
        ): Response {
            return ($this->callback)($request, $next);
        }
    };
}

/**
 * Run the callback with error_log() pointed at a fresh file and return what was logged.
 */
function captureErrorLog(
    Closure $callback,
): string {
    $directory = sys_get_temp_dir() . '/pipeline-log-' . bin2hex(random_bytes(8));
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

class RecordingUnhandledExceptionHandler implements UnhandledExceptionHandlerInterface
{
    /** @var list<array{Throwable, Request}> */
    public array $reported = [];

    /** @var list<array{Throwable, Request}> */
    public array $rendered = [];

    public function __construct(
        private readonly ?Response $response = null,
        private readonly ?Throwable $reportFailure = null,
        private readonly ?Throwable $renderFailure = null,
    ) {}

    public function report(
        Throwable $exception,
        Request $request,
    ): void {
        $this->reported[] = [$exception, $request];

        if ($this->reportFailure !== null) {
            throw $this->reportFailure;
        }
    }

    public function render(
        Throwable $exception,
        Request $request,
    ): ?Response {
        $this->rendered[] = [$exception, $request];

        if ($this->renderFailure !== null) {
            throw $this->renderFailure;
        }

        return $this->response;
    }
}

/**
 * Make the stub know exactly the given services.
 *
 * @param array<string, object> $services
 */
function pipelineContainer(
    ContainerInterface&Stub $container,
    array $services,
): ContainerInterface {
    $container->method('has')
        ->willReturnCallback(fn (string $id): bool => isset($services[$id]));
    $container->method('get')
        ->willReturnCallback(fn (string $id): object => $services[$id]);

    return $container;
}

it('executes single middleware', function () {
    $executed = false;

    $middleware = new class ($executed) implements MiddlewareInterface
    {
        public function __construct(
            private bool &$executed,
        ) {}

        public function handle(
            Request $request,
            callable $next,
        ): Response {
            $this->executed = true;

            return $next($request);
        }
    };

    $container = $this->createStub(ContainerInterface::class);
    $container->method('get')
        ->willReturn($middleware);

    $pipeline = new MiddlewarePipeline($container);
    $handler = fn (Request $r) => new Response('handler response');

    $response = $pipeline->process(
        middlewareClasses: ['TestMiddleware'],
        request: new Request(),
        handler: $handler,
    );

    expect($executed)->toBeTrue()
        ->and($response->body())->toBe('handler response');
});

it('executes multiple middleware in order', function () {
    $executionOrder = [];

    $middleware1 = new class ($executionOrder) implements MiddlewareInterface
    {
        public function __construct(
            private array &$executionOrder,
        ) {}

        public function handle(
            Request $request,
            callable $next,
        ): Response {
            $this->executionOrder[] = 'middleware1';

            return $next($request);
        }
    };

    $middleware2 = new class ($executionOrder) implements MiddlewareInterface
    {
        public function __construct(
            private array &$executionOrder,
        ) {}

        public function handle(
            Request $request,
            callable $next,
        ): Response {
            $this->executionOrder[] = 'middleware2';

            return $next($request);
        }
    };

    $container = $this->createStub(ContainerInterface::class);
    $container->method('get')
        ->willReturnCallback(fn (string $class) => match ($class) {
            'Middleware1' => $middleware1,
            'Middleware2' => $middleware2,
        });

    $pipeline = new MiddlewarePipeline($container);
    $handler = fn (Request $r) => new Response('handler response');

    $response = $pipeline->process(
        middlewareClasses: ['Middleware1', 'Middleware2'],
        request: new Request(),
        handler: $handler,
    );

    expect($executionOrder)->toBe(['middleware1', 'middleware2'])
        ->and($response->body())->toBe('handler response');
});

it('passes request through middleware chain', function () {
    $receivedRequest = null;

    $middleware = new class ($receivedRequest) implements MiddlewareInterface
    {
        public function __construct(
            private ?Request &$receivedRequest,
        ) {}

        public function handle(
            Request $request,
            callable $next,
        ): Response {
            $this->receivedRequest = $request;

            return $next($request);
        }
    };

    $container = $this->createStub(ContainerInterface::class);
    $container->method('get')
        ->willReturn($middleware);

    $pipeline = new MiddlewarePipeline($container);
    $originalRequest = new Request(
        server: ['REQUEST_METHOD' => 'POST'],
        query: ['foo' => 'bar'],
    );

    $handlerRequest = null;
    $handler = function (Request $r) use (&$handlerRequest) {
        $handlerRequest = $r;

        return new Response('handler response');
    };

    $pipeline->process(
        middlewareClasses: ['TestMiddleware'],
        request: $originalRequest,
        handler: $handler,
    );

    expect($receivedRequest)->toBe($originalRequest)
        ->and($handlerRequest)->toBe($originalRequest);
});

it('executes final handler after all middleware', function () {
    $executionOrder = [];

    $middleware1 = new class ($executionOrder) implements MiddlewareInterface
    {
        public function __construct(
            private array &$executionOrder,
        ) {}

        public function handle(
            Request $request,
            callable $next,
        ): Response {
            $this->executionOrder[] = 'middleware1';

            return $next($request);
        }
    };

    $middleware2 = new class ($executionOrder) implements MiddlewareInterface
    {
        public function __construct(
            private array &$executionOrder,
        ) {}

        public function handle(
            Request $request,
            callable $next,
        ): Response {
            $this->executionOrder[] = 'middleware2';

            return $next($request);
        }
    };

    $container = $this->createStub(ContainerInterface::class);
    $container->method('get')
        ->willReturnCallback(fn (string $class) => match ($class) {
            'Middleware1' => $middleware1,
            'Middleware2' => $middleware2,
        });

    $pipeline = new MiddlewarePipeline($container);
    $handler = function (Request $r) use (&$executionOrder) {
        $executionOrder[] = 'handler';

        return new Response('handler response');
    };

    $pipeline->process(
        middlewareClasses: ['Middleware1', 'Middleware2'],
        request: new Request(),
        handler: $handler,
    );

    expect($executionOrder)->toBe(['middleware1', 'middleware2', 'handler']);
});

it('allows middleware to short-circuit by returning early', function () {
    $middleware2Called = false;
    $handlerCalled = false;

    $middleware1 = new class () implements MiddlewareInterface
    {
        public function handle(
            Request $request,
            callable $next,
        ): Response {
            // Short-circuit by returning early without calling $next
            return new Response('Unauthorized', 401);
        }
    };

    $middleware2 = new class ($middleware2Called) implements MiddlewareInterface
    {
        public function __construct(
            private bool &$middleware2Called,
        ) {}

        public function handle(
            Request $request,
            callable $next,
        ): Response {
            $this->middleware2Called = true;

            return $next($request);
        }
    };

    $container = $this->createStub(ContainerInterface::class);
    $container->method('get')
        ->willReturnCallback(fn (string $class) => match ($class) {
            'Middleware1' => $middleware1,
            'Middleware2' => $middleware2,
        });

    $pipeline = new MiddlewarePipeline($container);
    $handler = function (Request $r) use (&$handlerCalled) {
        $handlerCalled = true;

        return new Response('handler response');
    };

    $response = $pipeline->process(
        middlewareClasses: ['Middleware1', 'Middleware2'],
        request: new Request(),
        handler: $handler,
    );

    expect($middleware2Called)->toBeFalse()
        ->and($handlerCalled)->toBeFalse()
        ->and($response->body())->toBe('Unauthorized')
        ->and($response->statusCode())->toBe(401);
});

it('allows middleware to modify request before passing', function () {
    $handlerRequest = null;

    // Middleware creates a new request with modified query parameters
    $middleware = new class () implements MiddlewareInterface
    {
        public function handle(
            Request $request,
            callable $next,
        ): Response {
            // Create modified request with additional query param
            $modifiedRequest = new Request(
                server: ['REQUEST_METHOD' => 'GET'],
                query: ['modified' => 'true'],
            );

            return $next($modifiedRequest);
        }
    };

    $container = $this->createStub(ContainerInterface::class);
    $container->method('get')
        ->willReturn($middleware);

    $pipeline = new MiddlewarePipeline($container);
    $originalRequest = new Request(
        server: ['REQUEST_METHOD' => 'GET'],
        query: ['original' => 'true'],
    );

    $handler = function (Request $r) use (&$handlerRequest) {
        $handlerRequest = $r;

        return new Response('handler response');
    };

    $pipeline->process(
        middlewareClasses: ['TestMiddleware'],
        request: $originalRequest,
        handler: $handler,
    );

    expect($handlerRequest)->not->toBe($originalRequest)
        ->and($handlerRequest->query('modified'))->toBe('true')
        ->and($handlerRequest->query('original'))->toBeNull();
});

it('allows middleware to modify response after receiving', function () {
    // Middleware wraps the response body with modified content
    $middleware = new class () implements MiddlewareInterface
    {
        public function handle(
            Request $request,
            callable $next,
        ): Response {
            $response = $next($request);

            // Create a modified response
            return new Response(
                body: 'MODIFIED: ' . $response->body(),
                statusCode: $response->statusCode(),
                headers: $response->headers(),
            );
        }
    };

    $container = $this->createStub(ContainerInterface::class);
    $container->method('get')
        ->willReturn($middleware);

    $pipeline = new MiddlewarePipeline($container);
    $handler = fn (Request $r) => new Response('original response');

    $response = $pipeline->process(
        middlewareClasses: ['TestMiddleware'],
        request: new Request(),
        handler: $handler,
    );

    expect($response->body())->toBe('MODIFIED: original response');
});

it('resolves middleware classes through container', function () {
    $resolvedClasses = [];

    $middleware = new class () implements MiddlewareInterface
    {
        public function handle(
            Request $request,
            callable $next,
        ): Response {
            return $next($request);
        }
    };

    $container = $this->createMock(ContainerInterface::class);
    $container->expects($this->exactly(2))
        ->method('get')
        ->willReturnCallback(function (string $class) use ($middleware, &$resolvedClasses) {
            $resolvedClasses[] = $class;

            return $middleware;
        });

    $pipeline = new MiddlewarePipeline($container);
    $handler = fn (Request $r) => new Response('handler response');

    $pipeline->process(
        middlewareClasses: ['App\\Middleware\\AuthMiddleware', 'App\\Middleware\\LogMiddleware'],
        request: new Request(),
        handler: $handler,
    );

    expect($resolvedClasses)->toBe([
        'App\\Middleware\\AuthMiddleware',
        'App\\Middleware\\LogMiddleware',
    ]);
});

it('handles empty middleware array (just runs handler)', function () {
    $handlerCalled = false;

    $container = $this->createMock(ContainerInterface::class);
    $container->expects($this->never())
        ->method('get');

    $pipeline = new MiddlewarePipeline($container);
    $handler = function (Request $r) use (&$handlerCalled) {
        $handlerCalled = true;

        return new Response('handler response');
    };

    $response = $pipeline->process(
        middlewareClasses: [],
        request: new Request(),
        handler: $handler,
    );

    expect($handlerCalled)->toBeTrue()
        ->and($response->body())->toBe('handler response');
});

it('propagates exceptions from middleware', function () {
    $middleware = new class () implements MiddlewareInterface
    {
        public function handle(
            Request $request,
            callable $next,
        ): Response {
            throw new RuntimeException('Middleware error');
        }
    };

    $container = $this->createStub(ContainerInterface::class);
    $container->method('get')
        ->willReturn($middleware);

    $pipeline = new MiddlewarePipeline($container);
    $handler = fn (Request $r) => new Response('handler response');

    expect(fn () => $pipeline->process(
        middlewareClasses: ['TestMiddleware'],
        request: new Request(),
        handler: $handler,
    ))->toThrow(RuntimeException::class, 'Middleware error');
});

it('propagates exceptions from handler', function () {
    $middleware = new class () implements MiddlewareInterface
    {
        public function handle(
            Request $request,
            callable $next,
        ): Response {
            return $next($request);
        }
    };

    $container = $this->createStub(ContainerInterface::class);
    $container->method('get')
        ->willReturn($middleware);

    $pipeline = new MiddlewarePipeline($container);
    $handler = function (Request $r): Response {
        throw new RuntimeException('Handler error');
    };

    expect(fn () => $pipeline->process(
        middlewareClasses: ['TestMiddleware'],
        request: new Request(),
        handler: $handler,
    ))->toThrow(RuntimeException::class, 'Handler error');
});

it('lets an unexpected exception through unchanged when no handler is bound', function () {
    $original = new RuntimeException('boom');
    $container = pipelineContainer($this->createStub(ContainerInterface::class), [
        'outer' => callbackMiddleware(fn (Request $request, callable $next): Response => $next($request)),
    ]);

    $caught = null;

    try {
        new MiddlewarePipeline($container)->process(
            middlewareClasses: ['outer'],
            request: new Request(),
            handler: function (Request $request) use ($original): Response {
                throw $original;
            },
        );
    } catch (Throwable $exception) {
        $caught = $exception;
    }

    expect($caught)->toBe($original);
});

it(
    'reports an unexpected exception with the request and returns the rendered response to the outer middleware',
    function () {
        $original = new RuntimeException('boom');
        $request = new Request();
        $handler = new RecordingUnhandledExceptionHandler(response: new Response('rendered', 500));
        $container = pipelineContainer($this->createStub(ContainerInterface::class), [
            'outer' => callbackMiddleware(
                fn (Request $request, callable $next): Response => $next($request)->withHeader('X-Outer', 'yes'),
            ),
            UnhandledExceptionHandlerInterface::class => $handler,
        ]);

        $response = new MiddlewarePipeline($container)->process(
            middlewareClasses: ['outer'],
            request: $request,
            handler: function (Request $request) use ($original): Response {
                throw $original;
            },
        );

        expect($handler->reported)->toBe([[$original, $request]])
            ->and($response->body())->toBe('rendered')
            ->and($response->statusCode())->toBe(500)
            ->and($response->headers())->toHaveKey('X-Outer', 'yes');
    },
);

it('reports an exception once and rethrows the same object when the handler does not render it', function () {
    $original = new RuntimeException('boom');
    $handler = new RecordingUnhandledExceptionHandler();
    $pass = callbackMiddleware(fn (Request $request, callable $next): Response => $next($request));
    $container = pipelineContainer($this->createStub(ContainerInterface::class), [
        'first' => $pass,
        'second' => $pass,
        'third' => $pass,
        UnhandledExceptionHandlerInterface::class => $handler,
    ]);

    $caught = null;

    try {
        new MiddlewarePipeline($container)->process(
            middlewareClasses: ['first', 'second', 'third'],
            request: new Request(),
            handler: function (Request $request) use ($original): Response {
                throw $original;
            },
        );
    } catch (Throwable $exception) {
        $caught = $exception;
    }

    expect($caught)->toBe($original)
        ->and($handler->reported)->toHaveCount(1)
        ->and($handler->rendered)->toHaveCount(1);
});

it('reports the same exception object again on the next request', function () {
    $original = new RuntimeException('boom');
    $handler = new RecordingUnhandledExceptionHandler();
    $container = pipelineContainer($this->createStub(ContainerInterface::class), [
        UnhandledExceptionHandlerInterface::class => $handler,
    ]);
    $pipeline = new MiddlewarePipeline($container);

    foreach ([1, 2] as $attempt) {
        try {
            $pipeline->process(
                middlewareClasses: [],
                request: new Request(),
                handler: function (Request $request) use ($original): Response {
                    throw $original;
                },
            );
        } catch (RuntimeException) {
        }
    }

    expect($handler->reported)->toHaveCount(2);
});

it('reports an exception thrown while a middleware is built', function () {
    $original = new RuntimeException('cannot build');
    $handler = new RecordingUnhandledExceptionHandler(response: new Response('rendered', 500));
    $container = $this->createStub(ContainerInterface::class);
    $container->method('has')
        ->willReturn(true);
    $container->method('get')
        ->willReturnCallback(fn (string $id): object => $id === 'broken' ? throw $original : $handler);

    $response = new MiddlewarePipeline($container)->process(
        middlewareClasses: ['broken'],
        request: new Request(),
        handler: fn (Request $request): Response => new Response('never'),
    );

    expect($handler->reported)->toHaveCount(1)
        ->and($handler->reported[0][0])->toBe($original)
        ->and($response->body())->toBe('rendered');
});

it('renders an HTTP exception thrown while the outermost middleware is built', function () {
    $container = $this->createStub(ContainerInterface::class);
    $container->method('get')
        ->willThrowException(new HttpException(statusCode: 503, message: 'Down for now'));

    $response = new MiddlewarePipeline($container)->process(
        middlewareClasses: ['outer'],
        request: new Request(),
        handler: fn (Request $request): Response => new Response('never'),
    );

    expect($response->statusCode())->toBe(503);
});

it('renders HTTP exceptions without asking the handler', function () {
    $handler = new RecordingUnhandledExceptionHandler(response: new Response('rendered', 500));
    $container = pipelineContainer($this->createStub(ContainerInterface::class), [
        UnhandledExceptionHandlerInterface::class => $handler,
    ]);

    $response = new MiddlewarePipeline($container)->process(
        middlewareClasses: [],
        request: new Request(),
        handler: function (Request $request): Response {
            throw new HttpException(statusCode: 403);
        },
    );

    expect($response->statusCode())->toBe(403)
        ->and($handler->reported)->toBeEmpty()
        ->and($handler->rendered)->toBeEmpty();
});

it('answers through the pipeline without reporting an unexpected exception', function () {
    $handler = new RecordingUnhandledExceptionHandler(response: new Response('rendered', 500));
    $container = pipelineContainer($this->createStub(ContainerInterface::class), [
        UnhandledExceptionHandlerInterface::class => $handler,
    ]);
    $response = null;

    $log = captureErrorLog(function () use ($container, &$response): void {
        $response = new MiddlewarePipeline($container)->process(
            middlewareClasses: [],
            request: new Request(server: ['HTTP_ACCEPT' => 'application/json']),
            handler: function (Request $request): Response {
                throw new HttpException(statusCode: 422, message: 'Invalid', data: ['link' => fn (): int => 1]);
            },
        );
    });

    expect($response?->statusCode())->toBe(422)
        ->and($handler->reported)->toBeEmpty()
        ->and($handler->rendered)->toBeEmpty()
        ->and(substr_count($log, 'Closure cannot be written as JSON'))->toBe(1);
});

it('reports a failure while an HTTP exception is rendered', function () {
    $failure = new RuntimeException('renderer broke');
    $handler = new RecordingUnhandledExceptionHandler(response: new Response('rendered', 500));
    $container = pipelineContainer($this->createStub(ContainerInterface::class), [
        UnhandledExceptionHandlerInterface::class => $handler,
    ]);
    /** @noinspection PhpMissingParentConstructorInspection - Test stub intentionally skips parent */
    $renderer = new class ($failure) extends ExceptionRenderer
    {
        /** @noinspection PhpMissingParentConstructorInspection */
        public function __construct(
            private readonly Throwable $failure,
        ) {}

        public function render(
            HttpExceptionInterface $exception,
            Request $request,
        ): Response {
            throw $this->failure;
        }
    };

    $response = new MiddlewarePipeline($container, $renderer)->process(
        middlewareClasses: [],
        request: new Request(),
        handler: function (Request $request): Response {
            throw new HttpException(statusCode: 404);
        },
    );

    expect($handler->reported)->toHaveCount(1)
        ->and($handler->reported[0][0])->toBe($failure)
        ->and($response->body())->toBe('rendered');
});

it('keeps the original exception and logs both when reporting fails, and still renders', function () {
    $original = new RuntimeException('original boom');
    $handler = new RecordingUnhandledExceptionHandler(
        response: new Response('rendered', 500),
        reportFailure: new LogicException('report broke'),
    );
    $container = pipelineContainer($this->createStub(ContainerInterface::class), [
        UnhandledExceptionHandlerInterface::class => $handler,
    ]);
    $response = null;

    $log = captureErrorLog(function () use ($container, $original, &$response): void {
        $response = new MiddlewarePipeline($container)->process(
            middlewareClasses: [],
            request: new Request(),
            handler: function (Request $request) use ($original): Response {
                throw $original;
            },
        );
    });

    expect($response?->body())->toBe('rendered')
        ->and($handler->rendered)->toHaveCount(1)
        ->and($log)->toContain('report broke')
        ->and($log)->toContain('original boom');
});

it('treats a render() that throws the original again as rendering nothing', function () {
    $original = new RuntimeException('original boom');
    $handler = new RecordingUnhandledExceptionHandler(renderFailure: $original);
    $logged = new LoggedExceptions();
    $container = pipelineContainer($this->createStub(ContainerInterface::class), [
        UnhandledExceptionHandlerInterface::class => $handler,
        LoggedExceptions::class => $logged,
    ]);
    $caught = null;

    $log = captureErrorLog(function () use ($container, $original, &$caught): void {
        try {
            new MiddlewarePipeline($container)->process(
                middlewareClasses: [],
                request: new Request(),
                handler: function (Request $request) use ($original): Response {
                    throw $original;
                },
            );
        } catch (Throwable $exception) {
            $caught = $exception;
        }
    });

    expect($caught)->toBe($original)
        ->and($log)->toBeEmpty()
        ->and($logged->has($original))->toBeFalse()
        ->and($handler->reported)->toHaveCount(1);
});

it('writes only the failure when rendering fails', function () {
    $original = new RuntimeException('original boom');
    $handler = new RecordingUnhandledExceptionHandler(renderFailure: new LogicException('render broke'));
    $logged = new LoggedExceptions();
    $container = pipelineContainer($this->createStub(ContainerInterface::class), [
        UnhandledExceptionHandlerInterface::class => $handler,
        LoggedExceptions::class => $logged,
    ]);

    $log = captureErrorLog(function () use ($container, $original): void {
        try {
            new MiddlewarePipeline($container)->process(
                middlewareClasses: [],
                request: new Request(),
                handler: function (Request $request) use ($original): Response {
                    throw $original;
                },
            );
        } catch (Throwable) {
        }
    });

    expect($log)->toContain('render broke')
        ->and($log)->toContain('RuntimeException: original boom in ')
        ->and(substr_count($log, (string) $original))->toBe(0)
        ->and($logged->has($original))->toBeFalse()
        ->and($handler->reported)->toHaveCount(1);
});

it('keeps the original exception and logs both when rendering fails', function () {
    $original = new RuntimeException('original boom');
    $handler = new RecordingUnhandledExceptionHandler(renderFailure: new LogicException('render broke'));
    $container = pipelineContainer($this->createStub(ContainerInterface::class), [
        UnhandledExceptionHandlerInterface::class => $handler,
    ]);
    $caught = null;

    $log = captureErrorLog(function () use ($container, $original, &$caught): void {
        try {
            new MiddlewarePipeline($container)->process(
                middlewareClasses: [],
                request: new Request(),
                handler: function (Request $request) use ($original): Response {
                    throw $original;
                },
            );
        } catch (Throwable $exception) {
            $caught = $exception;
        }
    });

    expect($caught)->toBe($original)
        ->and($log)->toContain('render broke')
        ->and($log)->toContain('original boom');
});

it('keeps the original exception when the handler cannot be built', function () {
    $original = new RuntimeException('original boom');
    $lookupFailure = new LogicException('cannot build handler');

    $hasThrows = $this->createStub(ContainerInterface::class);
    $hasThrows->method('has')
        ->willThrowException($lookupFailure);

    $getThrows = $this->createStub(ContainerInterface::class);
    $getThrows->method('has')
        ->willReturn(true);
    $getThrows->method('get')
        ->willThrowException($lookupFailure);

    foreach ([$hasThrows, $getThrows] as $container) {
        $caught = null;

        $log = captureErrorLog(function () use ($container, $original, &$caught): void {
            try {
                new MiddlewarePipeline($container)->process(
                    middlewareClasses: [],
                    request: new Request(),
                    handler: function (Request $request) use ($original): Response {
                        throw $original;
                    },
                );
            } catch (Throwable $exception) {
                $caught = $exception;
            }
        });

        expect($caught)->toBe($original)
            ->and($log)->toContain('cannot build handler')
            ->and($log)->toContain('original boom');
    }
});

/**
 * A container with the given middleware that cannot build the exception handler.
 *
 * @param array<string, object> $services
 */
function containerWithoutHandler(
    ContainerInterface&Stub $container,
    array $services,
): ContainerInterface {
    $container->method('has')
        ->willReturnCallback(function (string $id) use ($services): bool {
            if ($id === UnhandledExceptionHandlerInterface::class) {
                throw new LogicException('cannot build handler');
            }

            return isset($services[$id]);
        });
    $container->method('get')
        ->willReturnCallback(fn (string $id): object => $services[$id]);

    return $container;
}

it('leaves the original to a middleware that catches it when the handler cannot be built', function () {
    $original = new RuntimeException('original boom');
    $logged = new LoggedExceptions();
    $catcher = callbackMiddleware(function (Request $request, callable $next): Response {
        try {
            return $next($request);
        } catch (Throwable) {
            return new Response('answered');
        }
    });
    $container = containerWithoutHandler($this->createStub(ContainerInterface::class), [
        'catcher' => $catcher,
        LoggedExceptions::class => $logged,
    ]);
    $response = null;

    $log = captureErrorLog(function () use ($container, $original, &$response): void {
        $response = new MiddlewarePipeline($container)->process(
            middlewareClasses: ['catcher'],
            request: new Request(),
            handler: function (Request $request) use ($original): Response {
                throw $original;
            },
        );
    });

    expect($response?->body())->toBe('answered')
        ->and($log)->toContain('cannot build handler')
        ->and($log)->toContain('RuntimeException: original boom in ')
        ->and(substr_count($log, (string) $original))->toBe(0)
        ->and($logged->has($original))->toBeFalse();
});

it(
    'writes the original in full once when the handler cannot be built and nothing catches it',
    function (bool $loggedBefore) {
        $original = new RuntimeException('original boom');
        $logged = new LoggedExceptions();

        if ($loggedBefore) {
            $logged->add($original);
        }

        $pass = callbackMiddleware(fn (Request $request, callable $next): Response => $next($request));
        $container = containerWithoutHandler($this->createStub(ContainerInterface::class), [
            'first' => $pass,
            'second' => $pass,
            LoggedExceptions::class => $logged,
        ]);
        $caught = null;

        $log = captureErrorLog(function () use ($container, $original, &$caught): void {
            try {
                new MiddlewarePipeline($container)->process(
                    middlewareClasses: ['first', 'second'],
                    request: new Request(),
                    handler: function (Request $request) use ($original): Response {
                        throw $original;
                    },
                );
            } catch (Throwable $exception) {
                $caught = $exception;
            }
        });

        expect($caught)->toBe($original)
            ->and($log)->toContain('cannot build handler')
            ->and(substr_count($log, (string) $original))->toBe($loggedBefore ? 0 : 1)
            ->and($logged->has($original))->toBeTrue();
    },
)->with([
    'nothing logged yet' => [false],
    'logged already, for example by an inner pipeline' => [true],
]);

it('throws an ErrorReporterException in place of the original and logs both', function () {
    $original = new RuntimeException('original boom');
    $reporterFailure = new ErrorReporterException(
        message: 'reporter cannot run',
        previous: $original,
    );
    $handler = new RecordingUnhandledExceptionHandler(
        response: new Response('rendered', 500),
        reportFailure: $reporterFailure,
    );
    $pass = callbackMiddleware(fn (Request $request, callable $next): Response => $next($request));
    $container = pipelineContainer($this->createStub(ContainerInterface::class), [
        'first' => $pass,
        'second' => $pass,
        UnhandledExceptionHandlerInterface::class => $handler,
    ]);
    $caught = null;

    $log = captureErrorLog(function () use ($container, $original, &$caught): void {
        try {
            new MiddlewarePipeline($container)->process(
                middlewareClasses: ['first', 'second'],
                request: new Request(),
                handler: function (Request $request) use ($original): Response {
                    throw $original;
                },
            );
        } catch (Throwable $exception) {
            $caught = $exception;
        }
    });

    expect($caught)->toBe($reporterFailure)
        ->and($handler->reported)->toHaveCount(1)
        ->and($handler->rendered)->toHaveCount(1)
        ->and($log)->toContain('reporter cannot run')
        ->and($log)->toContain('original boom');
});

it('marks what it wrote when the reporters cannot run', function (bool $loggedBefore) {
    $original = new RuntimeException('original boom');
    $reporterFailure = new ErrorReporterException(
        message: 'reporter cannot run',
        previous: $original,
    );
    $handler = new RecordingUnhandledExceptionHandler(reportFailure: $reporterFailure);
    $logged = new LoggedExceptions();

    if ($loggedBefore) {
        $logged->add($original);
    }

    $container = pipelineContainer($this->createStub(ContainerInterface::class), [
        UnhandledExceptionHandlerInterface::class => $handler,
        LoggedExceptions::class => $logged,
    ]);

    $log = captureErrorLog(function () use ($container, $original): void {
        try {
            new MiddlewarePipeline($container)->process(
                middlewareClasses: [],
                request: new Request(),
                handler: function (Request $request) use ($original): Response {
                    throw $original;
                },
            );
        } catch (Throwable) {
        }
    });

    expect($log)->toContain('reporter cannot run')
        ->and(substr_count($log, (string) $original))->toBe($loggedBefore ? 0 : 1)
        ->and($logged->has($original))->toBeTrue()
        ->and($logged->has($reporterFailure))->toBeTrue();
})->with([
    'nothing logged yet' => [false],
    'the original is logged already' => [true],
]);

it('does not report an exception that an outer middleware catches and answers', function () {
    $original = new RuntimeException('boom');
    $handler = new RecordingUnhandledExceptionHandler();
    $container = pipelineContainer($this->createStub(ContainerInterface::class), [
        'outer' => callbackMiddleware(function (Request $request, callable $next): Response {
            try {
                return $next($request);
            } catch (RuntimeException) {
                return new Response('answered by the app', 503);
            }
        }),
        'inner' => callbackMiddleware(fn (Request $request, callable $next): Response => $next($request)),
        UnhandledExceptionHandlerInterface::class => $handler,
    ]);

    $response = new MiddlewarePipeline($container)->process(
        middlewareClasses: ['outer', 'inner'],
        request: new Request(),
        handler: function (Request $request) use ($original): Response {
            throw $original;
        },
    );

    expect($response->body())->toBe('answered by the app')
        ->and($handler->reported)->toBeEmpty();
});

it('does not report an exception that a middleware turns into an HTTP exception', function () {
    $original = new RuntimeException('boom');
    $handler = new RecordingUnhandledExceptionHandler();
    $container = pipelineContainer($this->createStub(ContainerInterface::class), [
        'outer' => callbackMiddleware(function (Request $request, callable $next): Response {
            try {
                return $next($request);
            } catch (RuntimeException $exception) {
                throw new HttpException(statusCode: 503, message: 'Try again later', previous: $exception);
            }
        }),
        'inner' => callbackMiddleware(fn (Request $request, callable $next): Response => $next($request)),
        UnhandledExceptionHandlerInterface::class => $handler,
    ]);

    $response = new MiddlewarePipeline($container)->process(
        middlewareClasses: ['outer', 'inner'],
        request: new Request(),
        handler: function (Request $request) use ($original): Response {
            throw $original;
        },
    );

    expect($response->statusCode())->toBe(503)
        ->and($handler->reported)->toBeEmpty();
});

it('reports an exception once when several middleware catch and rethrow it', function () {
    $original = new RuntimeException('boom');
    $handler = new RecordingUnhandledExceptionHandler();
    $rethrow = callbackMiddleware(function (Request $request, callable $next): Response {
        try {
            return $next($request);
        } catch (RuntimeException $exception) {
            throw $exception;
        }
    });
    $container = pipelineContainer($this->createStub(ContainerInterface::class), [
        'first' => $rethrow,
        'second' => $rethrow,
        'third' => $rethrow,
        UnhandledExceptionHandlerInterface::class => $handler,
    ]);
    $caught = null;

    try {
        new MiddlewarePipeline($container)->process(
            middlewareClasses: ['first', 'second', 'third'],
            request: new Request(),
            handler: function (Request $request) use ($original): Response {
                throw $original;
            },
        );
    } catch (Throwable $exception) {
        $caught = $exception;
    }

    expect($caught)->toBe($original)
        ->and($handler->reported)->toHaveCount(1);
});

it('reports only the new exception when a middleware wraps one', function () {
    $inner = new RuntimeException('inner boom');
    $handler = new RecordingUnhandledExceptionHandler();
    $container = pipelineContainer($this->createStub(ContainerInterface::class), [
        'wrapper' => callbackMiddleware(function (Request $request, callable $next): Response {
            try {
                return $next($request);
            } catch (RuntimeException $exception) {
                throw new LogicException('wrapped', previous: $exception);
            }
        }),
        'pass' => callbackMiddleware(fn (Request $request, callable $next): Response => $next($request)),
        UnhandledExceptionHandlerInterface::class => $handler,
    ]);
    $caught = null;

    try {
        new MiddlewarePipeline($container)->process(
            middlewareClasses: ['pass', 'wrapper', 'pass'],
            request: new Request(),
            handler: function (Request $request) use ($inner): Response {
                throw $inner;
            },
        );
    } catch (Throwable $exception) {
        $caught = $exception;
    }

    expect($caught)->toBeInstanceOf(LogicException::class)
        ->and($caught?->getPrevious())->toBe($inner)
        ->and($handler->reported)->toHaveCount(1)
        ->and($handler->reported[0][0])->toBe($caught);
});

it('reports a rendered exception once although an outer middleware catches everything', function () {
    $original = new RuntimeException('boom');
    $handler = new RecordingUnhandledExceptionHandler(response: new Response('rendered', 500));
    $sawException = false;
    $container = pipelineContainer($this->createStub(ContainerInterface::class), [
        'catch-all' => callbackMiddleware(function (Request $request, callable $next) use (&$sawException): Response {
            try {
                return $next($request);
            } catch (Throwable) {
                $sawException = true;

                return new Response('caught', 503);
            }
        }),
        UnhandledExceptionHandlerInterface::class => $handler,
    ]);

    $response = new MiddlewarePipeline($container)->process(
        middlewareClasses: ['catch-all'],
        request: new Request(),
        handler: function (Request $request) use ($original): Response {
            throw $original;
        },
    );

    expect($sawException)->toBeFalse()
        ->and($response->body())->toBe('rendered')
        ->and($handler->reported)->toHaveCount(1)
        ->and($handler->reported[0][0])->toBe($original);
});

it('reports with the request of the depth where the exception was thrown', function (?Response $rendered) {
    $original = new RuntimeException('boom');
    $changed = new Request(query: ['changed' => 'true']);
    $handler = new RecordingUnhandledExceptionHandler(response: $rendered);
    $container = pipelineContainer($this->createStub(ContainerInterface::class), [
        'outer' => callbackMiddleware(fn (Request $request, callable $next): Response => $next($request)),
        'changer' => callbackMiddleware(fn (Request $request, callable $next): Response => $next($changed)),
        UnhandledExceptionHandlerInterface::class => $handler,
    ]);

    try {
        new MiddlewarePipeline($container)->process(
            middlewareClasses: ['outer', 'changer'],
            request: new Request(),
            handler: function (Request $request) use ($original): Response {
                throw $original;
            },
        );
    } catch (RuntimeException) {
    }

    expect($handler->reported)->toHaveCount(1)
        ->and($handler->reported[0][1])->toBe($changed)
        ->and($handler->rendered[0][1])->toBe($changed);
})->with([
    'rendered' => [new Response('rendered', 500)],
    'not rendered' => [null],
]);

it('logs a failing report once and does not report again at the exit', function () {
    $original = new RuntimeException('original boom');
    $handler = new RecordingUnhandledExceptionHandler(reportFailure: new LogicException('report broke'));
    $pass = callbackMiddleware(fn (Request $request, callable $next): Response => $next($request));
    $container = pipelineContainer($this->createStub(ContainerInterface::class), [
        'first' => $pass,
        'second' => $pass,
        'third' => $pass,
        UnhandledExceptionHandlerInterface::class => $handler,
    ]);
    $caught = null;

    $log = captureErrorLog(function () use ($container, $original, &$caught): void {
        try {
            new MiddlewarePipeline($container)->process(
                middlewareClasses: ['first', 'second', 'third'],
                request: new Request(),
                handler: function (Request $request) use ($original): Response {
                    throw $original;
                },
            );
        } catch (Throwable $exception) {
            $caught = $exception;
        }
    });

    expect($caught)->toBe($original)
        ->and($handler->reported)->toHaveCount(1)
        ->and(substr_count($log, 'failed to report an exception'))->toBe(1);
});

it('throws an ErrorReporterException in place of a rendered page', function () {
    $original = new RuntimeException('original boom');
    $reporterFailure = new ErrorReporterException(
        message: 'reporter cannot run',
        previous: $original,
    );
    $handler = new RecordingUnhandledExceptionHandler(
        response: new Response('rendered', 500),
        reportFailure: $reporterFailure,
    );
    $pass = callbackMiddleware(fn (Request $request, callable $next): Response => $next($request));
    $container = pipelineContainer($this->createStub(ContainerInterface::class), [
        'first' => $pass,
        'second' => $pass,
        UnhandledExceptionHandlerInterface::class => $handler,
    ]);
    $response = null;
    $caught = null;

    captureErrorLog(function () use ($container, $original, &$response, &$caught): void {
        try {
            $response = new MiddlewarePipeline($container)->process(
                middlewareClasses: ['first', 'second'],
                request: new Request(),
                handler: function (Request $request) use ($original): Response {
                    throw $original;
                },
            );
        } catch (Throwable $exception) {
            $caught = $exception;
        }
    });

    expect($response)->toBeNull()
        ->and($caught)->toBe($reporterFailure)
        ->and($handler->rendered)->toHaveCount(1)
        ->and($handler->reported)->toHaveCount(1);
});

it('looks up a handler that cannot be built only once', function () {
    $original = new RuntimeException('original boom');
    $pass = callbackMiddleware(fn (Request $request, callable $next): Response => $next($request));
    $lookups = 0;
    $container = $this->createStub(ContainerInterface::class);
    $container->method('has')
        ->willReturnCallback(function (string $id) use (&$lookups): bool {
            if ($id === UnhandledExceptionHandlerInterface::class) {
                $lookups++;

                throw new LogicException('cannot build handler');
            }

            return true;
        });
    $container->method('get')
        ->willReturn($pass);
    $caught = null;

    captureErrorLog(function () use ($container, $original, &$caught): void {
        try {
            new MiddlewarePipeline($container)->process(
                middlewareClasses: ['first', 'second', 'third'],
                request: new Request(),
                handler: function (Request $request) use ($original): Response {
                    throw $original;
                },
            );
        } catch (Throwable $exception) {
            $caught = $exception;
        }
    });

    expect($caught)->toBe($original)
        ->and($lookups)->toBe(1);
});
