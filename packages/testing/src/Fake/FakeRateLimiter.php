<?php

declare(strict_types=1);

namespace Marko\Testing\Fake;

use Marko\Cache\Exceptions\CacheException;
use Marko\Cache\Exceptions\InvalidKeyException;
use Marko\Clock\SystemClock;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\RateLimiter\Contracts\RateLimiterInterface;
use Marko\RateLimiter\RateLimiter;
use Marko\RateLimiter\RateLimitResult;
use Marko\Testing\Exceptions\AssertionFailedException;
use Marko\Testing\Fake\RateLimiter\RecordedAttempt;
use Marko\Testing\Http\AssertionCounter;
use Psr\Clock\ClockInterface;
use Time\Duration;
use Time\TimeException;

/**
 * A rate limiter for tests: the real counting over a FakeCache on the same clock.
 *
 * Needs marko/ratelimiter. Pass a FakeClock to test the window.
 */
class FakeRateLimiter implements RateLimiterInterface
{
    /** @var list<RecordedAttempt> */
    public private(set) array $attempts = [];

    /** @var array<string, Duration|null> */
    private array $limited = [];

    private readonly RateLimiter $limiter;

    public function __construct(
        ?ClockInterface $clock = null,
    ) {
        $clock ??= new SystemClock();

        $this->limiter = new RateLimiter(new FakeCache($clock), $clock);
    }

    /**
     * Refuse the key from now on, until clear() is called for it.
     *
     * @param Duration|null $retryAfter Given to the caller; the decay of the attempt when null
     */
    public function limit(
        string $key,
        ?Duration $retryAfter = null,
    ): self {
        $this->limited[$key] = $retryAfter;

        return $this;
    }

    /**
     * @throws InvalidKeyException|CacheException|InvalidDurationException|TimeException
     */
    public function attempt(
        string $key,
        int $maxAttempts,
        Duration $decay,
    ): RateLimitResult {
        $result = array_key_exists($key, $this->limited)
            ? new RateLimitResult(false, 0, $this->limited[$key] ?? $decay)
            : $this->limiter->attempt($key, $maxAttempts, $decay);

        $this->attempts[] = new RecordedAttempt($key, $maxAttempts, $decay, $result->allowed());

        return $result;
    }

    /**
     * @throws InvalidKeyException
     */
    public function tooManyAttempts(
        string $key,
        int $maxAttempts,
    ): bool {
        return array_key_exists($key, $this->limited)
            || $this->limiter->tooManyAttempts($key, $maxAttempts);
    }

    /**
     * @throws InvalidKeyException
     */
    public function clear(
        string $key,
    ): void {
        unset($this->limited[$key]);

        $this->limiter->clear($key);
    }

    /**
     * @throws AssertionFailedException
     */
    public function assertAttempted(
        string $key,
        ?int $times = null,
    ): void {
        $actual = $this->attemptCount($key);

        $failed = $times === null
            ? $actual === 0
            : $actual !== $times;

        if ($failed) {
            throw AssertionFailedException::expectedRateLimitAttempt(
                key: $key,
                expected: $times,
                actual: $actual,
                attempted: $this->attemptedKeys(),
            );
        }

        AssertionCounter::passed();
    }

    /**
     * @throws AssertionFailedException
     */
    public function assertNotAttempted(
        string $key,
    ): void {
        $actual = $this->attemptCount($key);

        if ($actual > 0) {
            throw AssertionFailedException::unexpectedRateLimitAttempt(
                key: $key,
                actual: $actual,
                attempted: $this->attemptedKeys(),
            );
        }

        AssertionCounter::passed();
    }

    private function attemptCount(
        string $key,
    ): int {
        return count(array_filter($this->attempts, fn (RecordedAttempt $attempt): bool => $attempt->key === $key));
    }

    /**
     * @return list<string>
     */
    private function attemptedKeys(): array
    {
        return array_map(fn (RecordedAttempt $attempt): string => $attempt->key, $this->attempts);
    }
}
