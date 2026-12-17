<?php

declare(strict_types=1);

use Marko\Cache\CacheOperations;
use Marko\Cache\Config\CacheConfig;
use Marko\Cache\Redis\Config\RedisCacheConfig;
use Marko\Cache\Redis\Driver\RedisCacheDriver;
use Marko\Cache\Redis\Tests\Fixtures\IntegrationRedis;
use Marko\Cache\Signer\CacheValueSigner;
use Marko\Clock\SystemClock;
use Marko\Core\Path\ProjectPaths;
use Marko\Encryption\Config\EncryptionConfig;
use Marko\RateLimiter\RateLimiter;
use Marko\Testing\Fake\FakeConfigRepository;
use Psr\Clock\ClockInterface;
use Time\Duration;

/*
 * Runs RateLimiter on marko/cache-redis against a real Redis server (see
 * IntegrationRedis in marko/cache-redis for the environment variables). Part of
 * the integration-services group; the Tests job runs it too, against its own
 * Redis service.
 */

pest()->group('integration-services');

function createRateLimiterRedisCache(
    ClockInterface $clock,
): RedisCacheDriver {
    return new RedisCacheDriver(
        IntegrationRedis::connectionFactory(),
        new RedisCacheConfig(new FakeConfigRepository([
            'cache-redis.connection' => IntegrationRedis::CONNECTION,
            'cache-redis.prefix' => 'marko:test:' . bin2hex(random_bytes(6)) . ':',
        ])),
        new CacheConfig(
            new FakeConfigRepository([
                'cache.path' => '/tmp/cache',
                'cache.default_ttl' => 3600,
                'cache.driver' => 'redis',
            ]),
            new ProjectPaths(),
        ),
        new CacheValueSigner(new EncryptionConfig(new FakeConfigRepository([
            'encryption.key' => 'integration-signing-key',
            'encryption.previous_keys' => [],
        ]))),
        $clock,
        new CacheOperations(),
    );
}

describe('RateLimiter on a real Redis server', function (): void {
    beforeEach(function (): void {
        if (IntegrationRedis::unavailable()) {
            return;
        }

        $clock = new SystemClock();
        $this->cache = createRateLimiterRedisCache($clock);
        $this->limiter = new RateLimiter($this->cache, $clock);
    });

    afterEach(function (): void {
        if (isset($this->cache)) {
            $this->cache->clear();
        }
    });

    it('denies the third attempt with a positive retryAfter against redis', function (): void {
        $first = $this->limiter->attempt('203.0.113.50', 2, Duration::fromSeconds(60));
        $second = $this->limiter->attempt('203.0.113.50', 2, Duration::fromSeconds(60));
        $third = $this->limiter->attempt('203.0.113.50', 2, Duration::fromSeconds(60));

        expect($first->allowed())->toBeTrue()
            ->and($second->allowed())->toBeTrue()
            ->and($third->allowed())->toBeFalse()
            ->and($third->retryAfter() > Duration::fromSeconds(0))->toBeTrue()
            ->and($third->retryAfter() <= Duration::fromSeconds(60))->toBeTrue();
    })->skip(fn (): bool => IntegrationRedis::unavailable(), IntegrationRedis::skipReason());

    it('reports tooManyAttempts from a redis counter', function (): void {
        $this->limiter->attempt('203.0.113.50', 2, Duration::fromSeconds(60));
        $this->limiter->attempt('203.0.113.50', 2, Duration::fromSeconds(60));

        expect($this->limiter->tooManyAttempts('203.0.113.50', 2))->toBeTrue()
            ->and($this->limiter->tooManyAttempts('203.0.113.51', 2))->toBeFalse();
    })->skip(fn (): bool => IntegrationRedis::unavailable(), IntegrationRedis::skipReason());

    it('limits an IPv6 client against redis', function (): void {
        $this->limiter->attempt('2001:db8::1', 1, Duration::fromSeconds(60));
        $denied = $this->limiter->attempt('2001:db8::1', 1, Duration::fromSeconds(60));

        expect($denied->allowed())->toBeFalse()
            ->and($denied->retryAfter() > Duration::fromSeconds(0))->toBeTrue();
    })->skip(fn (): bool => IntegrationRedis::unavailable(), IntegrationRedis::skipReason());
});
