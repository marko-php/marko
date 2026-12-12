<?php

declare(strict_types=1);

namespace Marko\Cache\Memory\Driver;

use Marko\Cache\CacheItem;
use Marko\Cache\CacheOperations;
use Marko\Cache\Config\CacheConfig;
use Marko\Cache\Contracts\CacheInterface;
use Marko\Cache\Contracts\CacheItemInterface;
use Marko\Cache\Exceptions\InvalidKeyException;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Psr\Clock\ClockInterface;
use Time\Duration;

/**
 * In-memory array cache driver.
 *
 * Stores cache data in memory, in one instance shared by the whole
 * application. The data lives as long as the PHP process: one request
 * under PHP-FPM, every request in a long-running worker. It is never
 * shared between processes and is lost when the process ends - use
 * cache-file or cache-redis for persistent caching.
 *
 * Ideal for:
 * - Development and testing
 * - Single-request caching (e.g., avoiding duplicate queries)
 * - Environments where file/redis are unavailable
 */
class ArrayCacheDriver implements CacheInterface
{
    /**
     * @var array<string, array{value: mixed, expires_at: ?int, created_at: int}>
     */
    private array $storage = [];

    public function __construct(
        private readonly CacheConfig $config,
        private readonly ClockInterface $clock,
        private readonly CacheOperations $operations,
    ) {}

    /**
     * @throws InvalidKeyException
     */
    public function get(
        string $key,
        mixed $default = null,
    ): mixed {
        $this->validateKey($key);

        if (!isset($this->storage[$key])) {
            return $default;
        }

        if ($this->isExpired($this->storage[$key])) {
            unset($this->storage[$key]);

            return $default;
        }

        return $this->storage[$key]['value'];
    }

    /**
     * @throws InvalidKeyException|InvalidDurationException
     */
    public function set(
        string $key,
        mixed $value,
        ?Duration $ttl = null,
    ): bool {
        $this->validateKey($key);

        $now = $this->clock->now()->getTimestamp();

        $this->storage[$key] = [
            'value' => $value,
            'expires_at' => $this->expiresAt($ttl, $now),
            'created_at' => $now,
        ];

        return true;
    }

    /**
     * @throws InvalidKeyException
     */
    public function has(
        string $key,
    ): bool {
        $this->validateKey($key);

        if (!isset($this->storage[$key])) {
            return false;
        }

        if ($this->isExpired($this->storage[$key])) {
            unset($this->storage[$key]);

            return false;
        }

        return true;
    }

    /**
     * @throws InvalidKeyException
     */
    public function delete(
        string $key,
    ): bool {
        $this->validateKey($key);

        unset($this->storage[$key]);

        return true;
    }

    public function clear(): bool
    {
        $this->storage = [];

        return true;
    }

    /**
     * @throws InvalidKeyException
     */
    public function getItem(
        string $key,
    ): CacheItemInterface {
        $this->validateKey($key);

        if (!isset($this->storage[$key])) {
            return CacheItem::miss($key);
        }

        if ($this->isExpired($this->storage[$key])) {
            unset($this->storage[$key]);

            return CacheItem::miss($key);
        }

        $data = $this->storage[$key];
        $expiresAt = $data['expires_at'] !== null
            ? $this->clock->now()->setTimestamp($data['expires_at'])
            : null;

        return CacheItem::hit($key, $data['value'], $expiresAt);
    }

    /**
     * @throws InvalidKeyException
     */
    public function getMultiple(
        array $keys,
        mixed $default = null,
    ): iterable {
        $result = [];

        foreach ($keys as $key) {
            $result[$key] = $this->get($key, $default);
        }

        return $result;
    }

    /**
     * @throws InvalidKeyException|InvalidDurationException
     */
    public function setMultiple(
        array $values,
        ?Duration $ttl = null,
    ): bool {
        foreach ($values as $key => $value) {
            $this->set($key, $value, $ttl);
        }

        return true;
    }

    /**
     * @throws InvalidKeyException
     */
    public function deleteMultiple(
        array $keys,
    ): bool {
        foreach ($keys as $key) {
            $this->delete($key);
        }

        return true;
    }

    /**
     * @throws InvalidKeyException|InvalidDurationException
     */
    public function increment(
        string $key,
        Duration $ttl,
    ): int {
        $this->validateKey($key);

        $now = $this->clock->now()->getTimestamp();
        $expiresAt = $this->expiresAt($ttl, $now);

        if (
            !isset($this->storage[$key])
            || $this->isExpired($this->storage[$key])
        ) {
            $this->storage[$key] = [
                'value' => 1,
                'expires_at' => $expiresAt,
                'created_at' => $now,
            ];

            return 1;
        }

        $this->storage[$key]['value']++;

        return $this->storage[$key]['value'];
    }

    /**
     * Set-if-absent. The store lives in this process and nothing can suspend
     * between the check and the write, so no other caller can interleave.
     *
     * @throws InvalidKeyException|InvalidDurationException
     */
    public function add(
        string $key,
        mixed $value,
        ?Duration $ttl = null,
    ): bool {
        // Reject a negative ttl even when the key exists and the ttl goes unused.
        $this->expiresAt($ttl, $this->clock->now()->getTimestamp());

        if ($this->has($key)) {
            return false;
        }

        return $this->set($key, $value, $ttl);
    }

    /**
     * @throws InvalidKeyException|InvalidDurationException
     */
    public function remember(
        string $key,
        ?Duration $ttl,
        callable $callback,
    ): mixed {
        return $this->operations->remember($this, $key, $ttl, $callback);
    }

    /**
     * @throws InvalidKeyException
     */
    public function pull(
        string $key,
        mixed $default = null,
    ): mixed {
        return $this->operations->pull($this, $key, $default);
    }

    /**
     * @throws InvalidKeyException
     */
    public function forever(
        string $key,
        mixed $value,
    ): bool {
        return $this->operations->forever($this, $key, $value);
    }

    /**
     * @throws InvalidDurationException
     */
    private function expiresAt(
        ?Duration $ttl,
        int $now,
    ): ?int {
        $ttl ??= $this->config->defaultTtl();
        $seconds = Durations::toSeconds($ttl);

        return $seconds > 0 ? $now + $seconds : null;
    }

    /**
     * @throws InvalidKeyException
     */
    private function validateKey(
        string $key,
    ): void {
        if ($key === '') {
            throw InvalidKeyException::emptyKey();
        }

        if (!InvalidKeyException::isValidKey($key)) {
            throw InvalidKeyException::forKey($key);
        }
    }

    /**
     * @param array{value: mixed, expires_at: ?int, created_at: int} $data
     */
    private function isExpired(
        array $data,
    ): bool {
        if ($data['expires_at'] === null) {
            return false;
        }

        return $this->clock->now()->getTimestamp() > $data['expires_at'];
    }
}
