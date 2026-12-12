<?php

declare(strict_types=1);

namespace Marko\Authentication\Contracts;

use Marko\Authentication\AuthenticatableInterface;
use Marko\Authentication\Exceptions\TooManyLoginAttemptsException;
use Marko\Core\Exceptions\InvalidDurationException;
use SensitiveParameter;

/**
 * Limits password guessing against one account from one client.
 *
 * SessionGuard::attempt() calls ensureNotLockedOut() before it looks the user
 * up, then again with the user once the credentials resolve to one,
 * recordFailure() after every rejected attempt and clear() after a successful
 * one, so every login path through the guard is throttled.
 *
 * Passing the resolved $user counts failures and lockouts against a key built
 * from that user's auth identifier (still per client) rather than the
 * submitted spelling, so spellings the database treats as equal (accent or
 * collation variants) share one counter and one lockout. Identifiers that
 * resolve to no user keep the credential key. Because the guard checks the
 * user key before validating credentials, a locked-out user's password is not
 * checked.
 */
interface LoginThrottleInterface
{
    /**
     * Throw when these credentials (or the user they resolved to) are locked out for the current client.
     *
     * @param array<string, mixed> $credentials
     *
     * @throws TooManyLoginAttemptsException|InvalidDurationException
     */
    public function ensureNotLockedOut(
        string $guard,
        #[SensitiveParameter] array $credentials,
        ?AuthenticatableInterface $user = null,
    ): void;

    /**
     * Count a failed attempt, starting a lockout once the limit is reached.
     *
     * @param array<string, mixed> $credentials
     *
     * @throws InvalidDurationException
     */
    public function recordFailure(
        string $guard,
        #[SensitiveParameter] array $credentials,
        ?AuthenticatableInterface $user = null,
    ): void;

    /**
     * Forget the failures and lockouts recorded for these credentials, the resolved user and the client.
     *
     * @param array<string, mixed> $credentials
     */
    public function clear(
        string $guard,
        #[SensitiveParameter] array $credentials,
        ?AuthenticatableInterface $user = null,
    ): void;
}
