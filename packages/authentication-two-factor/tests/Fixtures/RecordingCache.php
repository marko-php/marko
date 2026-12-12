<?php

declare(strict_types=1);

namespace Marko\AuthenticationTwoFactor\Tests\Fixtures;

use Marko\Cache\Contracts\CacheInterface;
use Marko\Cache\Contracts\CacheItemInterface;
use Time\Duration;

/**
 * A cache that passes everything to another cache and remembers the lifetime
 * each write was given, so tests can pin what reaches the cache.
 */
class RecordingCache implements CacheInterface
{
    /**
     * @var list<array{method: string, key: string, value: mixed, ttl: ?Duration}>
     */
    public array $writes = [];

    public function __construct(
        private readonly CacheInterface $inner,
    ) {}

    /**
     * The lifetimes given to every write of $method on keys ending in $suffix, in order.
     *
     * @return list<?Duration>
     */
    public function ttls(
        string $method,
        string $suffix,
    ): array {
        $ttls = [];

        foreach ($this->writes as $write) {
            if (
                $write['method'] === $method
                && str_ends_with($write['key'], $suffix)
            ) {
                $ttls[] = $write['ttl'];
            }
        }

        return $ttls;
    }

    public function get(
        string $key,
        mixed $default = null,
    ): mixed {
        return $this->inner->get($key, $default);
    }

    public function set(
        string $key,
        mixed $value,
        ?Duration $ttl = null,
    ): bool {
        $this->writes[] = ['method' => 'set', 'key' => $key, 'value' => $value, 'ttl' => $ttl];

        return $this->inner->set($key, $value, $ttl);
    }

    public function has(
        string $key,
    ): bool {
        return $this->inner->has($key);
    }

    public function delete(
        string $key,
    ): bool {
        return $this->inner->delete($key);
    }

    public function clear(): bool
    {
        return $this->inner->clear();
    }

    public function getItem(
        string $key,
    ): CacheItemInterface {
        return $this->inner->getItem($key);
    }

    public function getMultiple(
        array $keys,
        mixed $default = null,
    ): iterable {
        return $this->inner->getMultiple($keys, $default);
    }

    public function setMultiple(
        array $values,
        ?Duration $ttl = null,
    ): bool {
        return $this->inner->setMultiple($values, $ttl);
    }

    public function deleteMultiple(
        array $keys,
    ): bool {
        return $this->inner->deleteMultiple($keys);
    }

    public function increment(
        string $key,
        Duration $ttl,
    ): int {
        $this->writes[] = ['method' => 'increment', 'key' => $key, 'value' => null, 'ttl' => $ttl];

        return $this->inner->increment($key, $ttl);
    }

    public function add(
        string $key,
        mixed $value,
        ?Duration $ttl = null,
    ): bool {
        $this->writes[] = ['method' => 'add', 'key' => $key, 'value' => $value, 'ttl' => $ttl];

        return $this->inner->add($key, $value, $ttl);
    }

    public function remember(
        string $key,
        ?Duration $ttl,
        callable $callback,
    ): mixed {
        return $this->inner->remember($key, $ttl, $callback);
    }

    public function pull(
        string $key,
        mixed $default = null,
    ): mixed {
        return $this->inner->pull($key, $default);
    }

    public function forever(
        string $key,
        mixed $value,
    ): bool {
        return $this->inner->forever($key, $value);
    }
}
