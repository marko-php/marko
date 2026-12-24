<?php

declare(strict_types=1);

namespace Marko\AuthenticationTwoFactor;

use Marko\Authentication\AuthManager;
use Marko\Authentication\Contracts\ChallengeableGuardInterface;
use Marko\Authentication\Exceptions\AuthException;
use Marko\AuthenticationTwoFactor\Config\TwoFactorConfig;
use Marko\AuthenticationTwoFactor\Contracts\TwoFactorAuthenticatableInterface;
use Marko\AuthenticationTwoFactor\Contracts\TwoFactorManagerInterface;
use Marko\AuthenticationTwoFactor\Event\TwoFactorChallengeFailedEvent;
use Marko\AuthenticationTwoFactor\Event\TwoFactorLockedOutEvent;
use Marko\AuthenticationTwoFactor\Exceptions\TooManyTwoFactorAttemptsException;
use Marko\AuthenticationTwoFactor\Exceptions\TwoFactorException;
use Marko\Cache\Contracts\CacheInterface;
use Marko\Cache\Exceptions\CacheException;
use Marko\Cache\Exceptions\InvalidKeyException;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Core\Event\EventDispatcherInterface;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Marko\RateLimiter\Contracts\RateLimiterInterface;
use Marko\Session\Exceptions\NoDriverException;
use Psr\Clock\ClockInterface;
use Time\Duration;

/**
 * Handles the two-factor step of a login held by TwoFactorLoginChallenge.
 *
 * After attempt() returns false with isPending() true, show the code form and
 * pass the submitted code to verify(). A valid TOTP or recovery code completes
 * the challenge on the guard, which logs the user in.
 *
 * Attempts are throttled per guard and pending user through marko/ratelimiter:
 * more than authentication-two-factor.throttle.max_attempts within
 * decay_seconds throws TooManyTwoFactorAttemptsException (429).
 *
 * Wrong codes are also counted per guard and user in the cache. At
 * authentication-two-factor.lockout.max_failed_attempts the pending login is
 * cancelled and every verify() throws TooManyTwoFactorAttemptsException for an
 * escalating lockout, until it ends. Only a correct code resets the count.
 */
readonly class TwoFactorChallenge
{
    public function __construct(
        private AuthManager $authManager,
        private TwoFactorManagerInterface $twoFactorManager,
        private TwoFactorConfig $twoFactorConfig,
        private RateLimiterInterface $rateLimiter,
        private EventDispatcherInterface $eventDispatcher,
        private CacheInterface $cache,
        private ClockInterface $clock,
    ) {}

    /**
     * Whether a user on $guard is waiting to enter a two-factor code.
     *
     * @throws AuthException|ConfigNotFoundException|NoDriverException|TwoFactorException
     */
    public function isPending(
        ?string $guard = null,
    ): bool {
        $challengeableGuard = $this->guard($guard);

        return $challengeableGuard->hasPendingChallenge()
            && $challengeableGuard->pendingChallengeName() === TwoFactorLoginChallenge::NAME;
    }

    /**
     * Check a TOTP or recovery code for the pending user, completing the login when it is valid.
     *
     * @param bool|null $remember Issue a remember-me cookie when the login completes;
     *                            null keeps the flag the login was attempted with
     * @throws AuthException|CacheException|ConfigNotFoundException|InvalidDurationException|InvalidKeyException|NoDriverException|TooManyTwoFactorAttemptsException|TwoFactorException
     */
    public function verify(
        string $code,
        ?bool $remember = null,
        ?string $guard = null,
    ): bool {
        $challengeableGuard = $this->guard($guard);
        $guardName = $challengeableGuard->getName();
        $user = $challengeableGuard->pendingChallengeUser();

        if (
            $user === null
            || $challengeableGuard->pendingChallengeName() !== TwoFactorLoginChallenge::NAME
        ) {
            throw TwoFactorException::noPendingTwoFactorChallenge($guardName);
        }

        if (!$user instanceof TwoFactorAuthenticatableInterface) {
            throw TwoFactorException::userNotTwoFactorAuthenticatable($user::class);
        }

        $this->assertNotLockedOut($guardName, $user);

        $throttleKey = "two_factor:$guardName:user:{$user->getAuthIdentifier()}";
        $attempt = $this->rateLimiter->attempt(
            $throttleKey,
            $this->twoFactorConfig->throttleMaxAttempts(),
            $this->twoFactorConfig->throttleDecay(),
        );

        if (!$attempt->allowed()) {
            throw TooManyTwoFactorAttemptsException::lockedOut(
                guard: $guardName,
                retryAfter: $attempt->retryAfter() ?? $this->twoFactorConfig->throttleDecay(),
            );
        }

        if (!$this->twoFactorManager->verify($user, $code, $guardName)) {
            $this->eventDispatcher->dispatch(new TwoFactorChallengeFailedEvent($user, $guardName));
            $this->recordFailure($challengeableGuard, $guardName, $user);

            return false;
        }

        $this->rateLimiter->clear($throttleKey);
        $this->cache->deleteMultiple([
            $this->lockoutKey($guardName, $user, 'failures'),
            $this->lockoutKey($guardName, $user, 'lockouts'),
            $this->lockoutKey($guardName, $user, 'lockout'),
        ]);
        $challengeableGuard->completeChallenge($remember);

        return true;
    }

    /**
     * @throws CacheException|ConfigNotFoundException|InvalidDurationException|InvalidKeyException|TwoFactorException
     */
    private function recordFailure(
        ChallengeableGuardInterface $challengeableGuard,
        string $guardName,
        TwoFactorAuthenticatableInterface $user,
    ): void {
        $failures = $this->cache->increment(
            $this->lockoutKey($guardName, $user, 'failures'),
            $this->twoFactorConfig->maxLockout()->multiplyBy(2),
        );

        if ($failures < $this->twoFactorConfig->lockoutMaxFailedAttempts()) {
            return;
        }

        $this->cache->delete($this->lockoutKey($guardName, $user, 'failures'));

        $lockouts = $this->cache->increment(
            $this->lockoutKey($guardName, $user, 'lockouts'),
            $this->twoFactorConfig->maxLockout()->multiplyBy(2),
        );
        $lockout = $this->lockoutDuration($lockouts);
        $this->cache->set(
            $this->lockoutKey($guardName, $user, 'lockout'),
            $this->clock->now()->getTimestamp() + Durations::toSeconds($lockout),
            $lockout,
        );
        $challengeableGuard->cancelChallenge();
        $this->eventDispatcher->dispatch(new TwoFactorLockedOutEvent($user, $guardName, $lockout));
    }

    /**
     * The lockout doubled for every lockout before this one, capped at the maximum lockout.
     *
     * @throws ConfigNotFoundException|InvalidDurationException|TwoFactorException
     */
    private function lockoutDuration(
        int $lockouts,
    ): Duration {
        $max = $this->twoFactorConfig->maxLockout();
        $duration = $this->twoFactorConfig->lockout();

        for ($i = 1; $i < $lockouts
            && $duration < $max; $i++) {
            $duration = $duration->multiplyBy(2);
        }

        return $duration > $max ? $max : $duration;
    }

    /**
     * @throws CacheException|InvalidDurationException|InvalidKeyException|TooManyTwoFactorAttemptsException
     */
    private function assertNotLockedOut(
        string $guardName,
        TwoFactorAuthenticatableInterface $user,
    ): void {
        $lockedUntil = $this->cache->get($this->lockoutKey($guardName, $user, 'lockout'));
        $secondsLeft = is_int($lockedUntil)
            ? $lockedUntil - $this->clock->now()->getTimestamp()
            : 0;

        if ($secondsLeft > 0) {
            throw TooManyTwoFactorAttemptsException::lockedOut(
                guard: $guardName,
                retryAfter: Durations::ofSeconds($secondsLeft, 'two-factor lockout cache entry'),
            );
        }
    }

    private function lockoutKey(
        string $guardName,
        TwoFactorAuthenticatableInterface $user,
        string $suffix,
    ): string {
        $identity = implode("\0", [$guardName, (string) $user->getAuthIdentifier()]);

        return 'two_factor_lockout.' . hash('xxh128', $identity) . '.' . $suffix;
    }

    /**
     * Abandon the pending login, e.g. from a "cancel" link on the code form.
     *
     * @throws AuthException|ConfigNotFoundException|NoDriverException|TwoFactorException
     */
    public function cancel(
        ?string $guard = null,
    ): void {
        $this->guard($guard)->cancelChallenge();
    }

    /**
     * @throws AuthException|ConfigNotFoundException|NoDriverException|TwoFactorException
     */
    private function guard(
        ?string $guard,
    ): ChallengeableGuardInterface {
        $resolved = $this->authManager->guard($guard);

        if (!$resolved instanceof ChallengeableGuardInterface) {
            throw TwoFactorException::guardNotChallengeable($resolved->getName());
        }

        return $resolved;
    }
}
