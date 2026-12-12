<?php

declare(strict_types=1);

namespace Marko\AuthenticationPasskey\Exceptions;

use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Marko\Routing\Exceptions\HttpException;
use Time\Duration;

/**
 * Too many passkey assertions failed from this client. Rendered as 429 Too
 * Many Requests with a Retry-After header.
 */
class TooManyPasskeyAttemptsException extends HttpException
{
    private int $retryAfterSeconds = 1;

    /**
     * @throws InvalidDurationException
     */
    public static function lockedOut(
        Duration $retryAfter,
    ): self {
        $retryAfterSeconds = max(1, Durations::toSeconds($retryAfter));
        $exception = new self(
            statusCode: 429,
            message: 'Too many passkey attempts. Please try again later.',
            headers: ['Retry-After' => (string) $retryAfterSeconds],
            data: ['retry_after' => $retryAfterSeconds],
            context: "Passkey assertions from this client are locked out for $retryAfterSeconds more seconds",
            suggestion: 'Wait until the lockout ends, or tune authentication-passkey.throttle (max_attempts, decay_seconds)',
        );
        $exception->retryAfterSeconds = $retryAfterSeconds;

        return $exception;
    }

    /**
     * Time until the client may try again.
     */
    public function getRetryAfter(): Duration
    {
        return Duration::fromSeconds($this->retryAfterSeconds);
    }
}
