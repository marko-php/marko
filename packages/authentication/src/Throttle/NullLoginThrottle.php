<?php

declare(strict_types=1);

namespace Marko\Authentication\Throttle;

use Marko\Authentication\AuthenticatableInterface;
use Marko\Authentication\Contracts\LoginThrottleInterface;
use SensitiveParameter;

/**
 * Bound when authentication.throttle.enabled is false: login attempts are not
 * throttled. Use it when the app throttles logins itself, for example from a
 * FailedLoginEvent observer or a reverse proxy.
 */
readonly class NullLoginThrottle implements LoginThrottleInterface
{
    public function ensureNotLockedOut(
        string $guard,
        #[SensitiveParameter] array $credentials,
        ?AuthenticatableInterface $user = null,
    ): void {}

    public function recordFailure(
        string $guard,
        #[SensitiveParameter] array $credentials,
        ?AuthenticatableInterface $user = null,
    ): void {}

    public function clear(
        string $guard,
        #[SensitiveParameter] array $credentials,
        ?AuthenticatableInterface $user = null,
    ): void {}
}
