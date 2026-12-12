<?php

declare(strict_types=1);

namespace Marko\Authentication\Exceptions;

use Marko\Core\Exceptions\HttpExceptionInterface;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Time\Duration;

/**
 * The user has made too many password confirmation attempts.
 *
 * Rendered as 429 Too Many Requests with a Retry-After header by the routing
 * pipeline wherever it is thrown; catch it to render your own confirmation page.
 */
class TooManyPasswordConfirmationAttemptsException extends AuthException implements HttpExceptionInterface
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
            message: 'Too many password confirmation attempts. Please try again later.',
            context: "Password confirmation attempts for this user are locked out for $retryAfterSeconds more seconds",
            suggestion: 'Wait until the lockout ends, or tune authentication.password_confirmation.throttle (max_attempts, decay_seconds)',
        );
        $exception->retryAfterSeconds = $retryAfterSeconds;

        return $exception;
    }

    /**
     * How long until the user may try again, in whole seconds and at least one.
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
