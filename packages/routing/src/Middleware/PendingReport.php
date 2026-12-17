<?php

declare(strict_types=1);

namespace Marko\Routing\Middleware;

use Marko\Routing\Http\Request;
use Marko\Routing\Http\UnhandledExceptionHandlerInterface;

/**
 * What the pipeline still needs to report an exception that nothing rendered:
 * the handler that was looked up and the request of the depth it was thrown at.
 */
readonly class PendingReport
{
    public function __construct(
        public UnhandledExceptionHandlerInterface $handler,
        public Request $request,
    ) {}
}
