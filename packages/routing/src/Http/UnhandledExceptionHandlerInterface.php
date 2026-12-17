<?php

declare(strict_types=1);

namespace Marko\Routing\Http;

use Marko\Routing\Exceptions\ErrorReporterException;
use Throwable;

/**
 * Sees every unexpected exception of the middleware pipeline together with its request.
 *
 * "Unexpected" is any throwable that is not an HttpExceptionInterface. The
 * pipeline calls report() and then render() once per exception, at the depth
 * the exception was thrown, so the outer middleware still run on a response
 * that render() returns. When render() returns null the exception goes on to
 * the global error handler.
 *
 * marko/routing binds UnhandledExceptionHandler; without a binding the hook is
 * off. Anything the handler throws is logged and the original exception goes
 * on, except an ErrorReporterException, which leaves the pipeline in place of it.
 */
interface UnhandledExceptionHandlerInterface
{
    /**
     * @throws ErrorReporterException When the configured reporters cannot run
     */
    public function report(
        Throwable $exception,
        Request $request,
    ): void;

    /**
     * The response to send, or null to let the global error handler answer.
     */
    public function render(
        Throwable $exception,
        Request $request,
    ): ?Response;
}
