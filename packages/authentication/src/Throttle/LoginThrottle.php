<?php

declare(strict_types=1);

namespace Marko\Authentication\Throttle;

use Marko\Authentication\AuthenticatableInterface;
use Marko\Authentication\Contracts\LoginThrottleInterface;
use Marko\Authentication\Exceptions\AuthException;
use Marko\Authentication\Exceptions\TooManyLoginAttemptsException;
use Marko\Authentication\Http\CurrentRequest;
use Marko\Cache\Contracts\CacheInterface;
use Marko\Cache\Exceptions\CacheException;
use Marko\Cache\Exceptions\InvalidKeyException;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Marko\RateLimiter\Contracts\RateLimitKeyResolverInterface;
use Psr\Clock\ClockInterface;
use SensitiveParameter;
use Time\Duration;

/**
 * Cache-backed login throttle keyed on the normalised login identifier
 * (every non-password credential, trimmed and lower-cased) plus the client.
 *
 * After maxAttempts failures within the decay Duration (60 seconds by
 * default), the identifier is locked out for that client for the lockout
 * Duration (60 seconds). Each further lockout while the previous one is
 * remembered doubles the length, up to the maximum lockout (3600 seconds).
 * Lockout history lasts twice the maximum lockout from the first lockout, and
 * a successful login clears it.
 *
 * The client is the bound RateLimitKeyResolverInterface's identity when
 * marko/ratelimiter is installed (IPv6 /64 bucketing), and the request's
 * address otherwise: the visitor's address behind a proxy in
 * routing.trusted_proxies, the peer's address from anyone else. Keying on
 * identifier and client together means an attacker cannot lock a user out from
 * every other network.
 *
 * When the credentials resolve to a user, failures and lockouts are counted on
 * a key built from that user's auth identifier instead (still per client), so
 * every spelling of the identifier that the database treats as equal shares
 * one counter and one lockout. Identifiers that resolve to no user keep the
 * credential key. clear() removes both keys.
 *
 * Cache failures propagate: the throttle fails closed rather than allowing
 * attempts it could not count.
 */
readonly class LoginThrottle implements LoginThrottleInterface
{
    private const string KEY_PREFIX = 'auth_throttle.';

    private const int DEFAULT_DECAY_SECONDS = 60;

    private const int DEFAULT_LOCKOUT_SECONDS = 60;

    private const int DEFAULT_MAX_LOCKOUT_SECONDS = 3600;

    private Duration $decay;

    private Duration $lockout;

    private Duration $maxLockout;

    /**
     * @throws AuthException
     */
    public function __construct(
        private ?CacheInterface $cache,
        private ClockInterface $clock,
        private CurrentRequest $currentRequest,
        private int $maxAttempts = 5,
        ?Duration $decay = null,
        ?Duration $lockout = null,
        ?Duration $maxLockout = null,
        private ?RateLimitKeyResolverInterface $rateLimitKeyResolver = null,
    ) {
        if ($maxAttempts < 1) {
            throw AuthException::invalidThrottleLimit(name: 'max_attempts', value: (string) $maxAttempts);
        }

        $this->decay = $this->positive($decay ?? Duration::fromSeconds(self::DEFAULT_DECAY_SECONDS), 'decay_seconds');
        $this->lockout = $this->positive(
            $lockout ?? Duration::fromSeconds(self::DEFAULT_LOCKOUT_SECONDS),
            'lockout_seconds',
        );
        $this->maxLockout = $this->positive(
            $maxLockout ?? Duration::fromSeconds(self::DEFAULT_MAX_LOCKOUT_SECONDS),
            'max_lockout_seconds',
        );
    }

    /**
     * @param array<string, mixed> $credentials
     *
     * @throws AuthException|CacheException|InvalidDurationException|InvalidKeyException|TooManyLoginAttemptsException
     */
    public function ensureNotLockedOut(
        string $guard,
        #[SensitiveParameter] array $credentials,
        ?AuthenticatableInterface $user = null,
    ): void {
        $lockedUntil = $this->cache()->get($this->key($guard, $credentials, 'lockout', $user));

        if (!is_int($lockedUntil)) {
            return;
        }

        $secondsLeft = $lockedUntil - $this->clock->now()->getTimestamp();

        if ($secondsLeft > 0) {
            throw TooManyLoginAttemptsException::lockedOut(
                guard: $guard,
                retryAfter: Duration::fromSeconds($secondsLeft),
            );
        }
    }

    /**
     * @param array<string, mixed> $credentials
     *
     * @throws AuthException|CacheException|InvalidKeyException|InvalidDurationException
     */
    public function recordFailure(
        string $guard,
        #[SensitiveParameter] array $credentials,
        ?AuthenticatableInterface $user = null,
    ): void {
        $cache = $this->cache();
        $failuresKey = $this->key($guard, $credentials, 'failures', $user);

        if ($cache->increment($failuresKey, $this->decay) < $this->maxAttempts) {
            return;
        }

        $cache->delete($failuresKey);

        $lockouts = $cache->increment(
            $this->key($guard, $credentials, 'lockouts', $user),
            $this->maxLockout->multiplyBy(2),
        );
        $duration = $this->lockoutDuration($lockouts);

        $cache->set(
            $this->key($guard, $credentials, 'lockout', $user),
            $this->clock->now()->getTimestamp() + Durations::toSeconds($duration),
            $duration,
        );
    }

    /**
     * @param array<string, mixed> $credentials
     *
     * @throws AuthException|InvalidKeyException
     */
    public function clear(
        string $guard,
        #[SensitiveParameter] array $credentials,
        ?AuthenticatableInterface $user = null,
    ): void {
        $keys = [];

        // The credential key that was used, and the user key when the credentials resolved to a user
        $subjects = $user === null ? [null] : [null, $user];

        foreach ($subjects as $subject) {
            foreach (['failures', 'lockouts', 'lockout'] as $suffix) {
                $keys[] = $this->key($guard, $credentials, $suffix, $subject);
            }
        }

        $this->cache()->deleteMultiple($keys);
    }

    /**
     * The lockout Duration doubled for every lockout before this one, capped at the maximum lockout.
     */
    private function lockoutDuration(
        int $lockouts,
    ): Duration {
        $duration = $this->lockout;

        for ($i = 1; $i < $lockouts
            && $duration < $this->maxLockout; $i++) {
            $duration = $duration->multiplyBy(2);
        }

        return $duration > $this->maxLockout ? $this->maxLockout : $duration;
    }

    /**
     * @throws AuthException
     */
    private function positive(
        Duration $duration,
        string $name,
    ): Duration {
        if (
            $duration->negative
            || $duration == Duration::fromSeconds(0)
        ) {
            throw AuthException::invalidThrottleLimit(name: $name, value: Durations::describe($duration));
        }

        return $duration;
    }

    /**
     * @throws AuthException
     */
    private function cache(): CacheInterface
    {
        return $this->cache ?? throw AuthException::throttleRequiresCache();
    }

    /**
     * @param array<string, mixed> $credentials
     */
    private function key(
        string $guard,
        #[SensitiveParameter] array $credentials,
        string $suffix,
        ?AuthenticatableInterface $user = null,
    ): string {
        $subject = $user === null
            ? [$this->identifier($credentials)]
            : ['user', (string) $user->getAuthIdentifier()];
        $identity = implode("\0", [$guard, ...$subject, $this->client()]);

        return self::KEY_PREFIX . hash('xxh128', $identity) . '.' . $suffix;
    }

    /**
     * Every non-password scalar credential, trimmed and lower-cased, so
     * "Admin@Example.com " and "admin@example.com" share one counter.
     *
     * @param array<string, mixed> $credentials
     */
    private function identifier(
        #[SensitiveParameter] array $credentials,
    ): string {
        $parts = [];

        foreach ($credentials as $name => $value) {
            if (
                str_contains(strtolower((string) $name), 'password')
                || !is_scalar($value)
            ) {
                continue;
            }

            $parts[(string) $name] = mb_strtolower(trim((string) $value));
        }

        ksort($parts);

        return http_build_query($parts);
    }

    private function client(): string
    {
        $request = $this->currentRequest->get();
        $ip = $request?->ip();

        if (
            $request === null
            || $ip === null
            || $ip === ''
        ) {
            return '';
        }

        return $this->rateLimitKeyResolver?->resolve($request) ?? $ip;
    }
}
