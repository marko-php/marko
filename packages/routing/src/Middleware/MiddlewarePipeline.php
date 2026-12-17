<?php

declare(strict_types=1);

namespace Marko\Routing\Middleware;

use JsonException;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Exceptions\HttpExceptionInterface;
use Marko\Routing\Exceptions\ErrorReporterException;
use Marko\Routing\Http\ExceptionRenderer;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;
use Marko\Routing\Http\UnhandledExceptionHandlerInterface;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Throwable;
use WeakMap;

readonly class MiddlewarePipeline
{
    public function __construct(
        private ContainerInterface $container,
        private ExceptionRenderer $exceptionRenderer = new ExceptionRenderer(),
    ) {}

    /**
     * Process the request through the middleware pipeline.
     *
     * An HttpExceptionInterface thrown by a middleware or the handler is
     * rendered into a response at the depth it was thrown, so every outer
     * middleware still runs on (and can decorate) the error response. Any
     * other throwable goes to the bound UnhandledExceptionHandlerInterface,
     * once, at the depth it was thrown; without a handler, or when the
     * handler renders nothing, it propagates unchanged.
     *
     * @param array<class-string<MiddlewareInterface>> $middlewareClasses
     * @param callable(Request): Response $handler
     * @throws JsonException|Throwable
     */
    public function process(
        array $middlewareClasses,
        Request $request,
        callable $handler,
    ): Response {
        return $this->run($middlewareClasses, $request, $handler, new WeakMap());
    }

    /**
     * @param array<class-string<MiddlewareInterface>> $middlewareClasses
     * @param callable(Request): Response $handler
     * @param WeakMap<Throwable, true> $handled Exceptions the handler has already seen in this request
     * @throws JsonException|Throwable
     */
    private function run(
        array $middlewareClasses,
        Request $request,
        callable $handler,
        WeakMap $handled,
    ): Response {
        try {
            if (empty($middlewareClasses)) {
                return $handler($request);
            }

            $middlewareClass = array_shift($middlewareClasses);
            /** @var MiddlewareInterface $middleware */
            $middleware = $this->container->get($middlewareClass);

            return $middleware->handle(
                $request,
                $this->run($middlewareClasses, ?, $handler, $handled),
            );
        } catch (HttpExceptionInterface $exception) {
            return $this->renderHttpException($exception, $request, $handled);
        } catch (Throwable $exception) {
            return $this->handleUnexpected($exception, $request, $handled);
        }
    }

    /**
     * An HTTP exception thrown by the rendering itself propagates; any other
     * failure of the rendering is an unexpected exception at this level.
     *
     * @param WeakMap<Throwable, true> $handled
     * @throws ContainerExceptionInterface|NotFoundExceptionInterface|Throwable
     */
    private function renderHttpException(
        HttpExceptionInterface $exception,
        Request $request,
        WeakMap $handled,
    ): Response {
        try {
            return $this->exceptionRenderer->render($exception, $request);
        } catch (HttpExceptionInterface $renderingException) {
            throw $renderingException;
        } catch (Throwable $renderingFailure) {
            return $this->handleUnexpected($renderingFailure, $request, $handled);
        }
    }

    /**
     * @param WeakMap<Throwable, true> $handled
     * @throws ContainerExceptionInterface|NotFoundExceptionInterface|Throwable
     */
    private function handleUnexpected(
        Throwable $exception,
        Request $request,
        WeakMap $handled,
    ): Response {
        if (isset($handled[$exception])) {
            throw $exception;
        }

        $handled[$exception] = true;

        try {
            $handler = $this->resolveHandler();
        } catch (Throwable $lookupFailure) {
            $this->log('The unhandled exception handler could not be built', $lookupFailure, $exception);

            throw $exception;
        }

        if ($handler === null) {
            throw $exception;
        }

        try {
            $handler->report($exception, $request);
        } catch (ErrorReporterException $reporterFailure) {
            // The app's reporters cannot run: that mistake must be seen, so it replaces the original.
            $this->log('The configured error reporters cannot run', $reporterFailure, $exception);
            $handled[$reporterFailure] = true;

            throw $reporterFailure;
        } catch (Throwable $reportFailure) {
            $this->log('The unhandled exception handler failed to report an exception', $reportFailure, $exception);
        }

        try {
            $response = $handler->render($exception, $request);
        } catch (Throwable $renderFailure) {
            $this->log('The unhandled exception handler failed to render an exception', $renderFailure, $exception);

            throw $exception;
        }

        return $response ?? throw $exception;
    }

    /**
     * The bound handler, or null when the app has none (the hook is then off).
     *
     * @throws ContainerExceptionInterface|NotFoundExceptionInterface
     */
    private function resolveHandler(): ?UnhandledExceptionHandlerInterface
    {
        if (!$this->container->has(UnhandledExceptionHandlerInterface::class)) {
            return null;
        }

        /** @var UnhandledExceptionHandlerInterface $handler */
        $handler = $this->container->get(UnhandledExceptionHandlerInterface::class);

        return $handler;
    }

    /**
     * Write what failed, the secondary throwable and the original to the PHP error log.
     */
    private function log(
        string $what,
        Throwable $secondary,
        Throwable $original,
    ): void {
        error_log("$what: $secondary\nOriginal exception: $original");
    }
}
