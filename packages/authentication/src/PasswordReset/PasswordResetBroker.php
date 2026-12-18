<?php

declare(strict_types=1);

namespace Marko\Authentication\PasswordReset;

use JsonException;
use Marko\Authentication\AuthenticatableInterface;
use Marko\Authentication\AuthManager;
use Marko\Authentication\CanResetPasswordInterface;
use Marko\Authentication\Config\AuthConfig;
use Marko\Authentication\Contracts\PasswordHasherInterface;
use Marko\Authentication\Contracts\PasswordResetBrokerInterface;
use Marko\Authentication\Contracts\PasswordResetTokenRepositoryInterface;
use Marko\Authentication\Contracts\ResetLinkNotifierInterface;
use Marko\Authentication\Event\PasswordResetEvent;
use Marko\Authentication\Exceptions\AuthException;
use Marko\Authentication\Exceptions\UserPersisterException;
use Marko\Authentication\UserPersisterResolver;
use Marko\Authentication\UserProviderResolver;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Core\Event\EventDispatcherInterface;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Marko\RateLimiter\Contracts\RateLimiterInterface;
use Marko\Session\Exceptions\NoDriverException;
use Psr\Clock\ClockInterface;
use Random\RandomException;
use SensitiveParameter;

/**
 * Issues and redeems password reset tokens.
 *
 * Tokens are 64 random bytes, sent to the user in hex and stored only as a SHA-256
 * hash with their creation time. A token is rejected once it is expire_seconds old.
 * Redeeming it goes through the repository's atomic consume(), which compares the
 * hash and deletes the token in one step, so it works once even when two requests
 * race. tokenIsValid() only reads and never consumes.
 *
 * Link requests are throttled to one per throttle_seconds per credentials (trimmed and
 * lowercased), whether or not a user matches, and answered with Throttled. A matched user is
 * then throttled on their own too, but that hit returns Sent without storing or sending, so
 * no status reveals which emails are registered.
 *
 * A successful reset ends the user's other sessions and remember-me tokens on every guard that uses the
 * reset provider and supports it, through the AuthManager. module.php passes the AuthManager only when a
 * session driver is bound; without one there are no sessions to end.
 */
readonly class PasswordResetBroker implements PasswordResetBrokerInterface
{
    private const int TOKEN_BYTES = 64;

    public function __construct(
        private AuthConfig $authConfig,
        private UserProviderResolver $userProviderResolver,
        private UserPersisterResolver $userPersisterResolver,
        private PasswordResetTokenRepositoryInterface $passwordResetTokenRepository,
        private ResetLinkNotifierInterface $resetLinkNotifier,
        private PasswordHasherInterface $passwordHasher,
        private RateLimiterInterface $rateLimiter,
        private EventDispatcherInterface $eventDispatcher,
        private ClockInterface $clock,
        private ?AuthManager $authManager = null,
    ) {}

    /**
     * @throws AuthException|UserPersisterException|ConfigNotFoundException|InvalidDurationException|JsonException|RandomException
     */
    public function sendResetLink(
        #[SensitiveParameter] array $credentials,
    ): ResetLinkStatus {
        $providerName = $this->authConfig->passwordResetProvider();
        // Resolve the persister up front so a missing one fails on every request,
        // not only for registered emails (which would reveal them) or later at reset().
        $this->userPersisterResolver->forProvider($providerName);
        $userProvider = $this->userProviderResolver->forProvider($providerName);

        if (!$this->attempt($this->credentialsThrottleKey($providerName, $credentials))) {
            return ResetLinkStatus::Throttled;
        }

        $user = $userProvider->retrieveByCredentials($credentials);

        if ($user === null) {
            return ResetLinkStatus::Sent;
        }

        // Silent, so a provider-matched variant of a registered email looks like an unregistered one.
        if (!$this->attempt("password_reset:$providerName:user:{$user->getAuthIdentifier()}")) {
            return ResetLinkStatus::Sent;
        }

        $this->userPersisterResolver->assertUserSupports($user, CanResetPasswordInterface::class, $providerName);

        $token = bin2hex(random_bytes(self::TOKEN_BYTES));
        $this->passwordResetTokenRepository->store(
            $user->getAuthIdentifier(),
            hash('sha256', $token),
            $this->clock->now(),
        );
        $this->resetLinkNotifier->send($user, $token);

        return ResetLinkStatus::Sent;
    }

    /**
     * @throws AuthException|UserPersisterException|ConfigNotFoundException|InvalidDurationException
     */
    public function tokenIsValid(
        #[SensitiveParameter] array $credentials,
        string $token,
    ): bool {
        $providerName = $this->authConfig->passwordResetProvider();
        // Resolve the persister up front, as reset() does, so a missing one fails on every
        // check rather than only for registered emails, and before a link is called valid
        // that reset() could not redeem.
        $this->userPersisterResolver->forProvider($providerName);
        $user = $this->resettableUser($providerName, $credentials);

        if ($user === null) {
            return false;
        }

        $record = $this->matchingRecord($user, $token);

        return $record !== null
            && !$this->isExpired($record);
    }

    /**
     * @throws AuthException|UserPersisterException|ConfigNotFoundException|InvalidDurationException|NoDriverException
     */
    public function reset(
        #[SensitiveParameter] array $credentials,
        string $token,
        #[SensitiveParameter] string $newPassword,
    ): ResetStatus {
        $providerName = $this->authConfig->passwordResetProvider();
        $userPersister = $this->userPersisterResolver->forProvider($providerName);
        $user = $this->resettableUser($providerName, $credentials);

        if ($user === null) {
            return ResetStatus::InvalidToken;
        }

        // Single use: consuming is atomic, so of two requests with one token only one gets the record, and the
        // token is gone before the password changes, whatever happens next.
        $record = $this->passwordResetTokenRepository->consume($user->getAuthIdentifier(), hash('sha256', $token));

        if (
            $record === null
            || $this->isExpired($record)
        ) {
            return ResetStatus::InvalidToken;
        }

        $user->setAuthPassword($this->passwordHasher->hash($newPassword));
        $userPersister->persist($user);
        $this->authManager?->logoutOtherDevicesForProvider($user, $providerName);
        $this->eventDispatcher->dispatch(new PasswordResetEvent($user));

        return ResetStatus::PasswordReset;
    }

    /**
     * The user matching $credentials, asserted to support password resets, or null when none matches.
     *
     * @param array<string, mixed> $credentials
     * @return CanResetPasswordInterface|null
     * @throws AuthException|UserPersisterException|ConfigNotFoundException
     */
    private function resettableUser(
        string $providerName,
        #[SensitiveParameter] array $credentials,
    ): ?AuthenticatableInterface {
        $user = $this->userProviderResolver->forProvider($providerName)->retrieveByCredentials($credentials);

        if ($user !== null) {
            $this->userPersisterResolver->assertUserSupports($user, CanResetPasswordInterface::class, $providerName);
        }

        return $user;
    }

    /**
     * The user's stored token record when $token hashes to it, or null. Does not check expiry.
     */
    private function matchingRecord(
        AuthenticatableInterface $user,
        string $token,
    ): ?PasswordResetTokenRecord {
        $record = $this->passwordResetTokenRepository->find($user->getAuthIdentifier());

        if (
            $record === null
            || !hash_equals($record->tokenHash, hash('sha256', $token))
        ) {
            return null;
        }

        return $record;
    }

    /**
     * @throws AuthException|ConfigNotFoundException|InvalidDurationException
     */
    private function isExpired(
        PasswordResetTokenRecord $record,
    ): bool {
        $expiresAt = $record->createdAt->getTimestamp() + Durations::toSeconds(
            $this->authConfig->passwordResetExpire(),
        );

        return $this->clock->now()->getTimestamp() >= $expiresAt;
    }

    /**
     * @throws AuthException|ConfigNotFoundException|InvalidDurationException
     */
    private function attempt(
        string $key,
    ): bool {
        return $this->rateLimiter->attempt(
            $key,
            1,
            $this->authConfig->passwordResetThrottle(),
        )->allowed();
    }

    /**
     * Trimmed and lowercased string values, recursively, with sorted keys, so spelling variants share a throttle key.
     *
     * @param array<array-key, mixed> $credentials
     * @return array<array-key, mixed>
     */
    private function normalised(
        #[SensitiveParameter] array $credentials,
    ): array {
        ksort($credentials);

        return array_map(
            fn (mixed $value): mixed => match (true) {
                is_string($value) => mb_strtolower(trim($value)),
                is_array($value) => $this->normalised($value),
                default => $value,
            },
            $credentials,
        );
    }

    /**
     * @param array<string, mixed> $credentials
     * @throws JsonException
     */
    private function credentialsThrottleKey(
        string $providerName,
        #[SensitiveParameter] array $credentials,
    ): string {
        $credentialsHash = hash('sha256', json_encode($this->normalised($credentials), JSON_THROW_ON_ERROR));

        return "password_reset:$providerName:credentials:$credentialsHash";
    }
}
