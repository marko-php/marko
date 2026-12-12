<?php

declare(strict_types=1);

namespace Marko\Authentication\Contracts;

use Marko\Authentication\PasswordReset\ResetLinkStatus;
use Marko\Authentication\PasswordReset\ResetStatus;
use Marko\Core\Exceptions\InvalidDurationException;
use SensitiveParameter;

interface PasswordResetBrokerInterface
{
    /**
     * Issue a reset token for the user matching $credentials and hand it to the notifier.
     *
     * Returns Sent whether or not a user matches, so the response does not reveal
     * which emails are registered. Returns Throttled for a repeat request with the same
     * credentials (compared trimmed and lowercased) inside
     * authentication.password_reset.throttle_seconds, whether or not a user matches.
     * A request that reaches an already-throttled user through different credentials
     * returns Sent without issuing a token or notifying.
     *
     * @param array<string, mixed> $credentials e.g. ['email' => $email]
     * @throws InvalidDurationException
     */
    public function sendResetLink(
        #[SensitiveParameter] array $credentials,
    ): ResetLinkStatus;

    /**
     * Read-only: true when $token is the current, unexpired token of the user matching $credentials.
     *
     * Never deletes or touches the token, so a page can check a link before showing the
     * new-password form. An unknown user, a wrong token, a used or replaced token and an
     * expired token all return false, so the result does not reveal which emails are registered.
     * A token this reports valid is one reset() accepts at the same moment.
     *
     * @param array<string, mixed> $credentials e.g. ['email' => $email]
     * @throws InvalidDurationException
     */
    public function tokenIsValid(
        #[SensitiveParameter] array $credentials,
        string $token,
    ): bool;

    /**
     * Set a new password for the user matching $credentials if $token is theirs and unexpired.
     *
     * The token is consumed atomically, so it can be redeemed once. On success the user is
     * persisted, the user's other sessions and remember-me tokens are ended on the guards
     * that support it, and PasswordResetEvent is dispatched. An unknown user and a wrong,
     * used or expired token all return InvalidToken, so the result does not reveal which
     * emails are registered.
     *
     * @param array<string, mixed> $credentials e.g. ['email' => $email]
     * @throws InvalidDurationException
     */
    public function reset(
        #[SensitiveParameter] array $credentials,
        string $token,
        #[SensitiveParameter] string $newPassword,
    ): ResetStatus;
}
