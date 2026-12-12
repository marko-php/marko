<?php

declare(strict_types=1);

namespace Marko\Session\Exceptions;

use Marko\Session\Middleware\SessionMiddleware;

class SessionNotStartedException extends SessionException
{
    public static function forOperation(
        string $operation,
    ): self {
        return new self(
            message: "Session not started: Cannot perform '$operation'",
            context: 'Attempted to access session data while no session was available: SessionMiddleware has not run for this request, or no request is being handled',
            suggestion: 'Make sure ' . SessionMiddleware::class . ' runs before the code that uses the session. A command or a queue job has no session',
        );
    }
}
