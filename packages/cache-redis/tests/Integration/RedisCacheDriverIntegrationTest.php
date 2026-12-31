<?php

declare(strict_types=1);

use Marko\Cache\CacheOperations;
use Marko\Cache\Config\CacheConfig;
use Marko\Cache\Exceptions\TamperedCacheValueException;
use Marko\Cache\Redis\Config\RedisCacheConfig;
use Marko\Cache\Redis\Driver\RedisCacheDriver;
use Marko\Cache\Redis\Tests\Fixtures\IntegrationRedis;
use Marko\Cache\Signer\CacheValueSigner;
use Marko\Clock\SystemClock;
use Marko\Core\Path\ProjectPaths;
use Marko\Encryption\Config\EncryptionConfig;
use Marko\Redis\RedisConnectionFactory;
use Marko\Testing\Fake\FakeConfigRepository;
use Time\Duration;

/*
 * Runs RedisCacheDriver against a real Redis server (see IntegrationRedis for the
 * environment variables). Part of the integration-services group; the Tests job
 * runs it too, against its own Redis service.
 */

pest()->group('integration-services');

function createIntegrationRedisDriver(
    RedisConnectionFactory $redisConnectionFactory,
    string $prefix,
): RedisCacheDriver {
    return new RedisCacheDriver(
        $redisConnectionFactory,
        new RedisCacheConfig(
            IntegrationRedis::CONNECTION,
            $prefix,
        ),
        new CacheConfig(
            new FakeConfigRepository([
                'cache.path' => '/tmp/cache',
                'cache.default_ttl' => 3600,
            ]),
            new ProjectPaths(),
        ),
        new CacheValueSigner(new EncryptionConfig(
            'integration-signing-key',
            'aes-256-gcm',
            [],
            true,
        )),
        new SystemClock(),
        new CacheOperations(),
    );
}

describe('RedisCacheDriver against a real Redis server', function (): void {
    beforeEach(function (): void {
        if (IntegrationRedis::unavailable()) {
            return;
        }

        $factory = IntegrationRedis::connectionFactory();
        $this->prefix = 'marko:test:' . bin2hex(random_bytes(6)) . ':';
        $this->connection = $factory->connection(IntegrationRedis::CONNECTION);
        $this->driver = createIntegrationRedisDriver($factory, $this->prefix);
    });

    afterEach(function (): void {
        if (isset($this->driver)) {
            $this->driver->clear();
        }
    });

    it('reads an incremented counter back as an int from redis', function (): void {
        $this->driver->increment('counter', Duration::fromSeconds(60));
        $this->driver->increment('counter', Duration::fromSeconds(60));

        $item = $this->driver->getItem('counter');

        expect($this->driver->get('counter'))->toBe(2)
            ->and($item->get())->toBe(2)
            ->and($item->expiresAt())->not->toBeNull()
            ->and($this->driver->getMultiple(['counter']))->toBe(['counter' => 2]);
    })->skip(fn (): bool => IntegrationRedis::unavailable(), IntegrationRedis::skipReason());

    it('reports an expiry until redis expires the key', function (): void {
        $this->driver->increment('counter', Duration::fromSeconds(60));
        $this->connection->client()->pexpire($this->prefix . 'counter', 450);

        $hitsWithoutExpiry = 0;

        // Redis ends the loop by expiring the key, so a slow machine only reads it fewer times.
        while (($item = $this->driver->getItem('counter'))->isHit()) {
            if ($item->expiresAt() === null) {
                $hitsWithoutExpiry++;
            }
        }

        expect($hitsWithoutExpiry)->toBe(0);
    })->skip(fn (): bool => IntegrationRedis::unavailable(), IntegrationRedis::skipReason());

    it('always leaves a ttl on the key after the first increment', function (): void {
        $client = $this->connection->client();
        $prefixedKey = $this->prefix . 'counter';

        expect($this->driver->increment('counter', Duration::fromSeconds(60)))->toBe(1)
            ->and($client->ttl($prefixedKey))->toBeGreaterThan(0)
            ->toBeLessThanOrEqual(60);
    })->skip(fn (): bool => IntegrationRedis::unavailable(), IntegrationRedis::skipReason());

    it('does not reset the ttl on a subsequent increment against redis', function (): void {
        $client = $this->connection->client();
        $prefixedKey = $this->prefix . 'counter';

        $this->driver->increment('counter', Duration::fromSeconds(60));
        $client->expire($prefixedKey, 500);
        $this->driver->increment('counter', Duration::fromSeconds(60));

        expect($client->ttl($prefixedKey))->toBeGreaterThan(60);
    })->skip(fn (): bool => IntegrationRedis::unavailable(), IntegrationRedis::skipReason());

    it('restores the ttl of a counter left without one against redis', function (): void {
        $client = $this->connection->client();
        $prefixedKey = $this->prefix . 'counter';
        $client->set($prefixedKey, '7');

        expect($this->driver->increment('counter', Duration::fromSeconds(60)))->toBe(8)
            ->and($client->ttl($prefixedKey))->toBeGreaterThan(0);
    })->skip(fn (): bool => IntegrationRedis::unavailable(), IntegrationRedis::skipReason());

    it('still rejects a tampered non-integer value from redis', function (): void {
        $this->connection->client()->set($this->prefix . 'key', serialize('unsigned'));

        expect(fn (): mixed => $this->driver->get('key'))
            ->toThrow(TamperedCacheValueException::class);
    })->skip(fn (): bool => IntegrationRedis::unavailable(), IntegrationRedis::skipReason());

    it('round-trips a signed value through redis', function (): void {
        $this->driver->set('key', ['a' => 1]);

        expect($this->driver->get('key'))->toBe(['a' => 1]);
    })->skip(fn (): bool => IntegrationRedis::unavailable(), IntegrationRedis::skipReason());

    it('rejects a signed value copied to another key in redis', function (): void {
        $client = $this->connection->client();
        $this->driver->set('role-alice', 'admin');
        $client->set($this->prefix . 'role-bob', $client->get($this->prefix . 'role-alice'));

        expect(fn (): mixed => $this->driver->get('role-bob'))
            ->toThrow(TamperedCacheValueException::class)
            ->and($this->driver->get('role-alice'))->toBe('admin');
    })->skip(fn (): bool => IntegrationRedis::unavailable(), IntegrationRedis::skipReason());

    it('clears keys with special characters under the prefix and nothing outside it', function (): void {
        $client = $this->connection->client();
        $outsideKey = 'marko:test:outside:' . bin2hex(random_bytes(6)) . ':wild*card';
        $client->set($outsideKey, 'keep');

        $keys = ['user:42', 'wild*card', '{braces}/[x]', 'path/to?key', 'back\\slash'];

        foreach ($keys as $key) {
            $this->driver->set($key, 'value');
        }

        $this->driver->clear();

        foreach ($keys as $key) {
            expect($this->driver->has($key))->toBeFalse();
        }

        expect($client->get($outsideKey))->toBe('keep');

        $client->del([$outsideKey]);
    })->skip(fn (): bool => IntegrationRedis::unavailable(), IntegrationRedis::skipReason());

    it('clears every prefixed key with SCAN and leaves other keys alone', function (): void {
        $client = $this->connection->client();
        $outsideKey = 'marko:test:outside:' . bin2hex(random_bytes(6));
        $client->set($outsideKey, 'keep');

        $values = [];

        foreach (range(1, 2500) as $i) {
            $values["key$i"] = $i;
        }

        $this->driver->setMultiple($values);
        $this->driver->clear();

        $remaining = $client->scan('0', ['MATCH' => $this->prefix . '*', 'COUNT' => 10000]);
        $outsideValue = $client->get($outsideKey);
        $client->del($outsideKey);

        expect($this->driver->has('key1'))->toBeFalse()
            ->and($this->driver->has('key2500'))->toBeFalse()
            ->and($remaining[1])->toBe([])
            ->and($outsideValue)->toBe('keep');
    })->skip(fn (): bool => IntegrationRedis::unavailable(), IntegrationRedis::skipReason());

    it('lets exactly one of two redis clients add the same key', function (): void {
        $other = createIntegrationRedisDriver(IntegrationRedis::connectionFactory(), $this->prefix);

        expect($this->driver->add('once', 'first', Duration::fromSeconds(60)))->toBeTrue()
            ->and($other->add('once', 'second', Duration::fromSeconds(60)))->toBeFalse()
            ->and($other->get('once'))->toBe('first');
    })->skip(fn (): bool => IntegrationRedis::unavailable(), IntegrationRedis::skipReason());

    it('returns true from add once the existing key has expired in redis', function (): void {
        $this->driver->set('key', 'original', Duration::fromSeconds(60));
        $this->connection->client()->pexpire($this->prefix . 'key', 1);
        usleep(20_000);

        expect($this->driver->add('key', 'new', Duration::fromSeconds(60)))->toBeTrue()
            ->and($this->driver->get('key'))->toBe('new');
    })->skip(fn (): bool => IntegrationRedis::unavailable(), IntegrationRedis::skipReason());

    it('applies the default ttl for a null add ttl and no expiry for 0 in redis', function (): void {
        $client = $this->connection->client();

        $this->driver->add('default-ttl', 'value');
        $this->driver->add('no-expiry', 'value', Duration::fromSeconds(0));

        expect($client->ttl($this->prefix . 'default-ttl'))->toBeGreaterThan(3500)
            ->toBeLessThanOrEqual(3600)
            ->and($client->ttl($this->prefix . 'no-expiry'))->toBe(-1)
            ->and($this->driver->get('no-expiry'))->toBe('value');
    })->skip(fn (): bool => IntegrationRedis::unavailable(), IntegrationRedis::skipReason());
});
