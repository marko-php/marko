<?php

declare(strict_types=1);

use Marko\Config\ConfigHydrator;
use Marko\RateLimiter\Config\RateLimiterConfig;
use Marko\RateLimiter\Exceptions\ClientIpException;
use Marko\Testing\Fake\FakeConfigRepository;
use Time\Duration;

describe('RateLimiterConfig', function (): void {
    it('ships default limits in the config file', function (): void {
        $config = require dirname(__DIR__, 2) . '/config/ratelimiter.php';

        expect($config['default_max_attempts'])->toBe(60)
            ->and($config['default_decay_seconds'])->toBe(60)
            ->and($config['ipv6_prefix'])->toBe(64);
    });

    it('hydrates RateLimiterConfig from the shipped config file', function (): void {
        $configFile = require dirname(__DIR__, 2) . '/config/ratelimiter.php';
        $values = [];

        foreach ($configFile as $key => $value) {
            $values["ratelimiter.$key"] = $value;
        }

        $config = new ConfigHydrator(new FakeConfigRepository($values))->hydrate(RateLimiterConfig::class);

        expect($config->defaultMaxAttempts)->toBe($configFile['default_max_attempts'])
            ->and($config->defaultDecay)->toEqual(Duration::fromSeconds($configFile['default_decay_seconds']))
            ->and($config->ipv6Prefix)->toBe($configFile['ipv6_prefix']);
    });

    it('ships no trusted_proxies key', function (): void {
        $config = require dirname(__DIR__, 2) . '/config/ratelimiter.php';

        expect($config)->not->toHaveKey('trusted_proxies');
    });

    it('rejects an IPv6 prefix outside 1 to 128 when RateLimiterConfig is built', function (int $prefix): void {
        $hydrator = new ConfigHydrator(new FakeConfigRepository([
            'ratelimiter.default_max_attempts' => 60,
            'ratelimiter.default_decay_seconds' => 60,
            'ratelimiter.ipv6_prefix' => $prefix,
        ]));

        expect(fn (): RateLimiterConfig => $hydrator->hydrate(RateLimiterConfig::class))
            ->toThrow(ClientIpException::class, "ratelimiter.ipv6_prefix must be between 1 and 128, got $prefix");
    })->with([0, -1, 129]);
});
