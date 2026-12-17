<?php

declare(strict_types=1);

namespace Marko\Routing\Middleware;

use JsonException;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Exceptions\HttpExceptionInterface;
use Marko\Routing\Exceptions\ErrorReporterException;
use Marko\Routing\Http\ExceptionRenderer;
use Marko\Routing\Http\FailureLog;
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
     * other throwable goes to the bound UnhandledExceptionHandlerInterface:
     * render() is called once, where it was thrown, and report() once, right
     * after render() returned a response, else when the exception leaves the
     * whole pipeline. An exception a middleware catches and answers is not
     * reported. Without a handler, or when the handler renders nothing, the
     * exception propagates unchanged. Whatever cannot be reported is written
     * to PHP's error log.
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
        /** @var WeakMap<Throwable, PendingReport|HandlerNotBuilt|true> $handled */
        $handled = new WeakMap();

        try {
            return $this->run($middlewareClasses, $request, $handler, $handled);
        } catch (Throwable $exception) {
            $this->reportPending($exception, $handled);

            throw $exception;
        }
    }

    /**
     * Report an exception that leaves the pipeline unrendered, unless it is finished.
     *
     * @param WeakMap<Throwable, PendingReport|HandlerNotBuilt|true> $handled
     * @throws ErrorReporterException
     */
    private function reportPending(
        Throwable $exception,
        WeakMap $handled,
    ): void {
        $pending = $handled[$exception] ?? null;

        if ($pending instanceof HandlerNotBuilt) {
            $handled[$exception] = true;
            $this->failureLog()->writeOriginal(
                'The unhandled exception handler could not be built, so the exception is written here',
                $exception,
            );

            return;
        }

        if (!$pending instanceof PendingReport) {
            return;
        }

        $handled[$exception] = true;

        $this->report($pending->handler, $exception, $pending->request, $handled);
    }

    /**
     * @param array<class-string<MiddlewareInterface>> $middlewareClasses
     * @param callable(Request): Response $handler
     * @param WeakMap<Throwable, PendingReport|HandlerNotBuilt|true> $handled Exceptions seen in this request, finished or still to report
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
     * @param WeakMap<Throwable, PendingReport|HandlerNotBuilt|true> $handled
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
     * @param WeakMap<Throwable, PendingReport|HandlerNotBuilt|true> $handled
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
            // A middleware further out may catch and log the original, so it is only named here.
            $this->failureLog()->write(
                [['The unhandled exception handler could not be built', $lookupFailure]],
                $exception,
                writesOriginal: false,
            );
            $handled[$exception] = new HandlerNotBuilt();

            throw $exception;
        }

        if ($handler === null) {
            throw $exception;
        }

        try {
            $response = $handler->render($exception, $request);
        } catch (Throwable $renderFailure) {
            // Throwing the exception again is how a handler says it renders nothing: no failure to write.
            if ($renderFailure !== $exception) {
                // The original is still reported at the exit, so it is only named here.
                $this->failureLog()->write(
                    [['The unhandled exception handler failed to render an exception', $renderFailure]],
                    $exception,
                    writesOriginal: false,
                );
            }

            $response = null;
        }

        if ($response === null) {
            $handled[$exception] = new PendingReport($handler, $request);

            throw $exception;
        }

        $this->report($handler, $exception, $request, $handled);

        return $response;
    }

    /**
     * @param WeakMap<Throwable, PendingReport|HandlerNotBuilt|true> $handled
     * @throws ErrorReporterException
     */
    private function report(
        UnhandledExceptionHandlerInterface $handler,
        Throwable $exception,
        Request $request,
        WeakMap $handled,
    ): void {
        try {
            $handler->report($exception, $request);
        } catch (ErrorReporterException $reporterFailure) {
            // The app's reporters cannot run: that mistake must be seen, so it replaces the original.
            $this->failureLog()->write(
                [['The configured error reporters cannot run', $reporterFailure]],
                $exception,
            );
            $handled[$reporterFailure] = true;

            throw $reporterFailure;
        } catch (Throwable $reportFailure) {
            $this->failureLog()->write(
                [['The unhandled exception handler failed to report an exception', $reportFailure]],
                $exception,
            );
        }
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

    private function failureLog(): FailureLog
    {
        return new FailureLog($this->container);
    }
}
