<?php

declare(strict_types=1);

namespace Marko\Authentication\Exceptions;

use Marko\Core\Exceptions\HttpExceptionInterface;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Time\Duration;

/**
 * Login attempts for these credentials are locked out for this client.
 *
 * Rendered as 429 Too Many Requests with a Retry-After header by the routing
 * pipeline wherever it is thrown; catch it to render your own login page.
 */
class TooManyLoginAttemptsException extends AuthException implements HttpExceptionInterface
{
    private int $retryAfterSeconds = 1;

    /**
     * @throws InvalidDurationException
     */
    public static function lockedOut(
        string $guard,
        Duration $retryAfter,
    ): self {
        $retryAfterSeconds = max(1, Durations::toSeconds($retryAfter));
        $exception = new self(
            message: 'Too many login attempts. Please try again later.',
            context: "Login attempts on guard '$guard' for these credentials are locked out for this client for $retryAfterSeconds more seconds",
            suggestion: 'Wait until the lockout ends, or tune authentication.throttle (max_attempts, decay_seconds, lockout_seconds, max_lockout_seconds)',
        );
        $exception->retryAfterSeconds = $retryAfterSeconds;

        return $exception;
    }

    /**
     * How long until the client may try again, in whole seconds and at least one.
     */
    public function getRetryAfter(): Duration
    {
        return Duration::fromSeconds($this->retryAfterSeconds);
    }

    public function getStatusCode(): int
    {
        return 429;
    }

    /**
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        return ['Retry-After' => (string) $this->retryAfterSeconds];
    }

    /**
     * @return array<string, mixed>
     */
    public function getResponseData(): array
    {
        return [
            'message' => $this->getMessage(),
            'retry_after' => $this->retryAfterSeconds,
        ];
    }
}
