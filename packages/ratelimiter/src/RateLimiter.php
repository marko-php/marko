<?php

declare(strict_types=1);

namespace Marko\RateLimiter;

use DateTimeImmutable;
use Marko\Cache\Contracts\CacheInterface;
use Marko\Cache\Exceptions\CacheException;
use Marko\Cache\Exceptions\InvalidKeyException;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Marko\RateLimiter\Contracts\RateLimiterInterface;
use Psr\Clock\ClockInterface;
use Time\Duration;
use Time\TimeException;

readonly class RateLimiter implements RateLimiterInterface
{
    public function __construct(
        private CacheInterface $cache,
        private ClockInterface $clock,
    ) {}

    /**
     * A cache failure propagates as a CacheException: the limiter fails closed
     * rather than allowing a request it could not count.
     *
     * @throws InvalidKeyException|CacheException|InvalidDurationException|TimeException
     */
    public function attempt(
        string $key,
        int $maxAttempts,
        Duration $decay,
    ): RateLimitResult {
        $cacheKey = $this->getCacheKey($key);
        $count = $this->cache->increment($cacheKey, $decay);

        if ($count > $maxAttempts) {
            $item = $this->cache->getItem($cacheKey);
            $retryAfter = null;

            if (
                $item->isHit()
                && $item->expiresAt() !== null
            ) {
                $retryAfter = Durations::between(
                    $this->clock->now(),
                    DateTimeImmutable::createFromInterface($item->expiresAt()),
                );
            }

            return new RateLimitResult(
                allowed: false,
                remaining: 0,
                retryAfter: $retryAfter ?? $decay,
            );
        }

        return new RateLimitResult(
            allowed: true,
            remaining: max(0, $maxAttempts - $count),
        );
    }

    /**
     * @throws InvalidKeyException
     */
    public function tooManyAttempts(
        string $key,
        int $maxAttempts,
    ): bool {
        $attempts = (int) $this->cache->get($this->getCacheKey($key), 0);

        return $attempts >= $maxAttempts;
    }

    /**
     * @throws InvalidKeyException
     */
    public function clear(
        string $key,
    ): void {
        $this->cache->delete($this->getCacheKey($key));
    }

    /**
     * Hash the caller's key so any string (an IPv6 address, an email, a route
     * name) becomes a short, fixed-length cache key that keeps the identifier
     * itself out of the cache.
     */
    private function getCacheKey(
        string $key,
    ): string {
        return 'rate_limit.' . hash('xxh128', $key);
    }
}
