<?php

declare(strict_types=1);

use Marko\Cache\Contracts\CacheInterface;
use Marko\Cache\Contracts\CacheItemInterface;
use Marko\Health\Checks\CacheHealthCheck;
use Marko\Health\Value\HealthStatus;
use Marko\Testing\Fake\FakeCache;
use Time\Duration;

it('checks cache read/write via CacheHealthCheck', function (): void {
    $check = new CacheHealthCheck(new FakeCache());

    expect($check->getName())->toBe('cache');

    $result = $check->check();

    expect($result->status)->toBe(HealthStatus::Healthy)
        ->and($result->name)->toBe('cache');
});

it('returns unhealthy status when cache write fails', function (): void {
    $cache = new class () implements CacheInterface
    {
        public function get(
            string $key,
            mixed $default = null,
        ): null {
            return null;
        }

        public function set(
            string $key,
            mixed $value,
            ?Duration $ttl = null,
        ): bool {
            throw new RuntimeException('Cache unavailable');
        }

        public function has(
            string $key,
        ): bool {
            return false;
        }

        public function delete(
            string $key,
        ): bool {
            return false;
        }

        public function clear(): bool
        {
            return false;
        }

        public function getItem(
            string $key,
        ): CacheItemInterface {
            throw new RuntimeException('Not implemented');
        }

        public function getMultiple(
            array $keys,
            mixed $default = null,
        ): iterable {
            return [];
        }

        public function setMultiple(
            array $values,
            ?Duration $ttl = null,
        ): bool {
            return false;
        }

        public function deleteMultiple(
            array $keys,
        ): bool {
            return false;
        }

        public function increment(
            string $key,
            Duration $ttl,
        ): int {
            return 1;
        }

        public function add(
            string $key,
            mixed $value,
            ?Duration $ttl = null,
        ): bool {
            throw new RuntimeException('Not implemented');
        }

        public function remember(
            string $key,
            ?Duration $ttl,
            callable $callback,
        ): mixed {
            throw new RuntimeException('Not implemented');
        }

        public function pull(
            string $key,
            mixed $default = null,
        ): mixed {
            throw new RuntimeException('Not implemented');
        }

        public function forever(
            string $key,
            mixed $value,
        ): bool {
            throw new RuntimeException('Not implemented');
        }
    };

    $check = new CacheHealthCheck($cache);
    $result = $check->check();

    expect($result->status)->toBe(HealthStatus::Unhealthy)
        ->and($result->message)->toBe('Cache read/write failed')
        ->and($result->exception)->toBeInstanceOf(RuntimeException::class)
        ->and($result->exception?->getMessage())->toBe('Cache unavailable');
});
