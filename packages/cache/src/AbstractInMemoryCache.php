<?php

declare(strict_types=1);

namespace Marko\Cache;

use Marko\Cache\Contracts\CacheInterface;
use Marko\Cache\Contracts\CacheItemInterface;
use Marko\Cache\Exceptions\InvalidKeyException;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Psr\Clock\ClockInterface;
use Time\Duration;

/**
 * Cache that keeps its data in this PHP process, for drivers and fakes that
 * need no server. The subclass only says which ttl a write without one gets.
 */
abstract class AbstractInMemoryCache implements CacheInterface
{
    /**
     * @var array<string, array{value: mixed, expires_at: ?int, created_at: int}>
     */
    private array $storage = [];

    public function __construct(
        protected readonly ClockInterface $clock,
        private readonly CacheOperations $operations = new CacheOperations(),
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
     * @throws InvalidKeyException|ConfigNotFoundException|InvalidDurationException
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
     * @throws InvalidKeyException|ConfigNotFoundException|InvalidDurationException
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
     * @throws InvalidKeyException|ConfigNotFoundException|InvalidDurationException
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
     * @throws InvalidKeyException|ConfigNotFoundException|InvalidDurationException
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
     * The keys that hold a live value. Reading them removes nothing, so a
     * fake can list them without changing what the code under test sees.
     *
     * @return list<string>
     */
    protected function liveKeys(): array
    {
        $keys = array_filter(
            array_keys($this->storage),
            fn (int|string $key): bool => !$this->isExpired($this->storage[$key]),
        );

        return array_map(strval(...), array_values($keys));
    }

    /**
     * The ttl of a write that passes none. Asked on every write, so a changed
     * setting applies at once.
     *
     * @throws ConfigNotFoundException|InvalidDurationException
     */
    abstract protected function defaultTtl(): Duration;

    /**
     * @throws ConfigNotFoundException|InvalidDurationException
     */
    private function expiresAt(
        ?Duration $ttl,
        int $now,
    ): ?int {
        $ttl ??= $this->defaultTtl();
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
