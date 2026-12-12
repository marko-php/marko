<?php

declare(strict_types=1);

namespace Marko\AuthenticationTwoFactor\Exceptions;

use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Marko\Routing\Exceptions\HttpException;
use Time\Duration;

/**
 * Too many two-factor codes were tried for this pending user.
 *
 * Rendered as 429 Too Many Requests with a Retry-After header by the routing
 * pipeline wherever it is thrown; catch it to render your own challenge page.
 */
class TooManyTwoFactorAttemptsException extends HttpException
{
    /**
     * @throws InvalidDurationException
     */
    public static function lockedOut(
        string $guard,
        Duration $retryAfter,
    ): self {
        $retryAfterSeconds = max(1, Durations::toSeconds($retryAfter));

        return new self(
            statusCode: 429,
            message: 'Too many two-factor attempts. Please try again later.',
            headers: ['Retry-After' => (string) $retryAfterSeconds],
            data: ['retry_after' => $retryAfterSeconds],
            context: "Two-factor codes for this pending user on guard '$guard' are locked out for $retryAfterSeconds more seconds",
            suggestion: 'Wait until the lockout ends, or tune authentication-two-factor.throttle (max_attempts, decay_seconds)',
        );
    }

    /**
     * Time until the user may try again, in whole seconds.
     */
    public function getRetryAfter(): Duration
    {
        return Duration::fromSeconds((int) $this->getHeaders()['Retry-After']);
    }
}
