<?php

declare(strict_types=1);

namespace Marko\Session\Exceptions;

class NoActiveRequestException extends SessionException
{
    public static function forMessageResponse(
        string $type,
    ): self {
        return new self(
            message: "Cannot answer with a '$type' message: no HTTP request is being handled",
            context: 'MessageResponder chooses between a redirect and JSON from the request being handled, and a console command or a queue job has none',
            suggestion: 'Return the message response from a controller action. A command or a queue job has no client to answer',
        );
    }
}
