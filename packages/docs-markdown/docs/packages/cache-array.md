---
title: marko/cache-array
description: In-memory cache driver — stores data for the life of the PHP process with zero I/O overhead.
---

In-memory cache driver --- stores data for the life of the PHP process with zero I/O overhead. The array cache driver keeps all cached data in a PHP array. The package registers `CacheInterface` as a singleton, so every service that injects it shares one cache per application. The data lives as long as the PHP process: one request under PHP-FPM, every request in a long-running worker. It is ideal for development, testing, and deduplication (e.g., avoiding duplicate database queries within one request).

The cache is not cleared between requests, because features such as login lockouts and rate limits count in it. It does not implement `ResettableInterface`. Each process has its own cache, so with several workers each one counts on its own. Inject `CacheInterface`; type-hinting `ArrayCacheDriver` itself gives you a separate instance.

An expired entry is removed only when it is read again, or on `clear()`. In a long-running worker, memory grows with the number of keys, so use another driver there.

Implements `CacheInterface` from [marko/cache](/docs/packages/cache/).

## Installation

```bash
composer require marko/cache-array
```

This automatically installs `marko/cache`.

## Configuration

Installing the package binds `CacheInterface` to the array driver; there is no driver setting. The default lifetime comes from `config/cache.php`:

```php title="config/cache.php"
<?php

declare(strict_types=1);

return [
    'default_ttl' => 3600,
];
```

## Usage

Once configured, inject `CacheInterface` as usual --- the array driver is used automatically:

```php title="app/web/src/Service/ExpensiveService.php"
<?php

declare(strict_types=1);

namespace App\Web\Service;

use Marko\Cache\Contracts\CacheInterface;

class ExpensiveService
{
    public function __construct(
        private CacheInterface $cache,
    ) {}

    public function compute(
        string $key,
    ): array {
        if ($this->cache->has($key)) {
            return $this->cache->get($key);
        }

        $result = $this->doExpensiveWork($key);
        $this->cache->set($key, $result);

        return $result;
    }
}
```

### When to Use

- **Development** --- Fast iteration without external dependencies
- **Testing** --- Predictable cache behavior, isolated per application
- **Deduplication** --- Cache expensive computations within the process

For persistent caching, use `marko/cache-file` or `marko/cache-redis`.

### Atomic Locks

The package also binds `LockStoreInterface` to `Marko\Cache\Memory\Lock\ArrayLockStore` as a singleton, so [atomic locks](/docs/packages/cache/#atomic-locks) work through `LockFactoryInterface`. Its scope is `LockScope::Process`: locks live in memory and exclude callers **in the same PHP process only**. Use it in tests, and use `marko/cache-redis` for real cross-worker exclusion. Construct it with a `FakeClock` to expire locks without sleeping:

```php
use Marko\Cache\Memory\Lock\ArrayLockStore;
use Marko\Testing\Fake\FakeClock;
use Time\Duration;

$clock = new FakeClock('2026-01-01 12:00:00 UTC');
$store = new ArrayLockStore($clock);

$store->acquire('video-pipeline:42', 'owner-a', Duration::fromSeconds(30));
$clock->travel('+30 seconds');

$store->currentOwner('video-pipeline:42'); // null: the lock expired
```

`ArrayLockStore` keeps fractions of a second, so a lock taken with `Duration::fromMilliseconds(1500)` expires after 1.5 seconds.

Both the cache driver and the lock store build on the in-memory base classes `Marko\Cache\AbstractInMemoryCache` and `Marko\Cache\Lock\InMemoryLockStore` from `marko/cache`.

### Testing Without This Package

You do not need this package to test code that uses the cache or locks. [`FakeCache`](/docs/packages/testing/#fakecache) and [`FakeLockFactory`](/docs/packages/testing/#fakelockfactory) from `marko/testing` need no wiring. An app that runs on `marko/cache-redis` or `marko/cache-file` cannot install `marko/cache-array` next to it, because both bind `CacheInterface`, so use the fakes there.

### Time and Expiry

The driver reads the current time through the PSR-20 `ClockInterface` from [`marko/clock`](/docs/packages/clock/), which the container injects. In tests, construct it with a [`FakeClock`](/docs/packages/testing/#fakeclock) and call `travel()` to cross a TTL boundary exactly, without `sleep()`:

```php
use Marko\Cache\CacheOperations;
use Marko\Cache\Config\CacheConfig;
use Marko\Cache\Memory\Driver\ArrayCacheDriver;
use Marko\Core\Path\ProjectPaths;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;
use Time\Duration;

$clock = new FakeClock('2026-01-01 12:00:00 UTC');
$cache = new ArrayCacheDriver(
    new CacheConfig(new FakeConfigRepository(['cache.default_ttl' => 3600]), new ProjectPaths()),
    $clock,
    new CacheOperations(),
);

$cache->set('report', $report, Duration::fromMinutes(5));
$clock->travel('+301 seconds');

$cache->has('report'); // false
```

## API Reference

Implements all methods from `CacheInterface`. See [marko/cache](/docs/packages/cache/) for the full contract.

| Method | Description |
|---|---|
| `get(string $key, mixed $default = null): mixed` | Retrieve a value, or `$default` if missing/expired |
| `set(string $key, mixed $value, ?Duration $ttl = null): bool` | Store a value with optional TTL (defaults to `default_ttl` from config) |
| `has(string $key): bool` | Check if a non-expired entry exists |
| `delete(string $key): bool` | Remove an entry |
| `clear(): bool` | Remove all entries |
| `getItem(string $key): CacheItemInterface` | Retrieve a `CacheItem` with hit/miss metadata |
| `getMultiple(array $keys, mixed $default = null): iterable` | Retrieve multiple values at once |
| `setMultiple(array $values, ?Duration $ttl = null): bool` | Store multiple values at once |
| `deleteMultiple(array $keys): bool` | Remove multiple entries at once |
| `increment(string $key, Duration $ttl): int` | Atomically increment an integer counter; TTL applied only on first increment |
| `add(string $key, mixed $value, ?Duration $ttl = null): bool` | Store a value only if the key is absent or expired; `false` when an unexpired value exists |
| `remember(string $key, ?Duration $ttl, callable $callback): mixed` | Return the cached value, or compute and store it on a miss (delegates to [`CacheOperations`](/docs/packages/cache/#cacheoperations)) |
| `pull(string $key, mixed $default = null): mixed` | Get a value and delete it (delegates to `CacheOperations`) |
| `forever(string $key, mixed $value): bool` | Store a value with no expiry (delegates to `CacheOperations`) |

`add()` checks and writes the in-process store with nothing in between, so it is atomic within the process. The store itself is per-process, so use `marko/cache-file` or `marko/cache-redis` when `add()` must be atomic across requests.

TTL behavior: a positive `Duration` sets an expiration timestamp relative to the injected clock. A `null` TTL falls back to the configured `default_ttl` (an integer number of seconds in config). A zero `Duration` means the entry never expires. A negative `Duration` throws `Marko\Core\Exceptions\InvalidDurationException`. The driver stores whole seconds, so a fraction rounds up: `1.2` seconds lives 2 seconds. Expired entries are lazily purged on the next read.
