---
title: marko/cache-redis
description: Redis cache driver — fast, persistent caching backed by Redis for production workloads.
---

Redis cache driver --- fast, persistent caching backed by Redis for production workloads. Stores HMAC-signed, serialized data in Redis with automatic TTL expiration. Values are tamper-evident: reads verify the signature before deserializing, so modified entries are rejected loudly. Supports key prefixing to isolate cache namespaces. The Redis connection itself (host, port, database, password, TLS) comes from [`marko/redis`](/docs/packages/redis/), so the cache can share a server with other Redis-backed packages or get a connection of its own.

Implements `CacheInterface` from [`marko/cache`](/docs/packages/cache/).

## Installation

```bash
composer require marko/cache-redis
```

This automatically installs `marko/cache`, [`marko/redis`](/docs/packages/redis/) (which brings `predis/predis`), and [`marko/encryption`](/docs/packages/encryption/). A non-empty `encryption.key` is required; reads and writes throw `Marko\Cache\Exceptions\TamperedCacheValueException` if the key is empty, an entry in `encryption.previous_keys` is malformed, or a stored value's HMAC does not verify with the current key or a listed previous key (see [Rotating the Key](/docs/packages/encryption/#rotating-the-key)). Values are signed by the shared [`CacheValueSigner`](/docs/packages/cache/#cachevaluesigner) from `marko/cache`.

```php title="config/encryption.php"
<?php

declare(strict_types=1);

use Marko\Config\Env;

return [
    'key' => Env::string('ENCRYPTION_KEY', ''),
];
```

Generate a key and write it to `.env` (see [Generating a Key](/docs/packages/encryption/#generating-a-key)):

```bash
marko encryption:key --write
```

## Configuration

Installing the package binds `CacheInterface` to the Redis driver; there is no driver setting. The default lifetime comes from `config/cache.php`:

```php title="config/cache.php"
<?php

declare(strict_types=1);

return [
    'default_ttl' => 3600,
];
```

The package ships `config/cache-redis.php`. It names the [`marko/redis`](/docs/packages/redis/) connection to use and the key prefix; the connection settings themselves live in `config/redis.php`. No hand-written binding is needed:

```php title="config/cache-redis.php"
<?php

declare(strict_types=1);

use Marko\Config\Env;

return [
    'connection' => 'default',
    'prefix' => Env::string('CACHE_PREFIX', 'marko:cache:'),
];
```

| Key | Env var | Default | Description |
|---|---|---|---|
| `connection` | --- | `default` | A connection name from `redis.connections` in `config/redis.php`. A name that is not configured throws `Marko\Redis\Exceptions\RedisConnectionException` listing the configured names |
| `prefix` | `CACHE_PREFIX` | `marko:cache:` | Prefix added to every cache key |

Set `REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD`, `REDIS_DATABASE` and `REDIS_SCHEME` to configure the `default` connection. See [`marko/redis`](/docs/packages/redis/#configuration) for every connection key and for TLS.

### A Separate Cache Database

To keep the cache on its own database (what `REDIS_CACHE_DATABASE` used to do), add a `cache` connection and point the cache at it:

```php title="config/redis.php"
<?php

declare(strict_types=1);

use Marko\Config\Env;
use Marko\Config\Range;

return [
    'connections' => [
        'cache' => [
            'host' => Env::string('REDIS_HOST', '127.0.0.1'),
            'port' => Env::int('REDIS_PORT', 6379, Range::between(1, 65535)),
            'password' => Env::nullableString('REDIS_PASSWORD'),
            'database' => Env::int('REDIS_CACHE_DATABASE', 1, Range::atLeast(0)),
            'scheme' => Env::string('REDIS_SCHEME', 'tcp'),
        ],
    ],
];
```

```php title="config/cache-redis.php"
<?php

declare(strict_types=1);

use Marko\Config\Env;

return [
    'connection' => 'cache',
    'prefix' => Env::string('CACHE_PREFIX', 'marko:cache:'),
];
```

The connection opens on first use. If the connection cannot be opened (the server is unreachable, TLS fails, or the login or database selection is rejected), a `RedisConnectionException` names the host and port and points to `config/redis.php`. The Predis exception is the previous exception.

### Upgrading from 0.11

`Marko\Cache\Redis\RedisConnection` and `Marko\Cache\Redis\Exceptions\RedisConnectionException` are gone; use `Marko\Redis\RedisConnectionFactoryInterface` and `Marko\Redis\Exceptions\RedisConnectionException` from `marko/redis`. The `host`, `port`, `password`, `database` and `scheme` keys moved from `config/cache-redis.php` to `redis.connections.{name}` in `config/redis.php`, and `REDIS_CACHE_DATABASE` is no longer read: the `default` connection uses `REDIS_DATABASE`. Use a `cache` connection, as above, to keep a separate database. `RedisCacheDriver`'s constructor now takes a `RedisConnectionFactoryInterface` and a `RedisCacheConfig` instead of a `RedisConnection`.

## Usage

Once configured, inject `CacheInterface` as usual --- the Redis driver is used automatically:

```php title="app/web/src/Service/SessionStore.php"
<?php

declare(strict_types=1);

namespace App\Web\Service;

use Marko\Cache\Contracts\CacheInterface;
use Time\Duration;

class SessionStore
{
    public function __construct(
        private CacheInterface $cache,
    ) {}

    public function getSession(
        string $token,
    ): ?array {
        return $this->cache->get("session.$token");
    }

    public function saveSession(
        string $token,
        array $data,
    ): void {
        $this->cache->set("session.$token", $data, Duration::fromMinutes(30));
    }
}
```

### When to Use

- **Production workloads** with high read/write throughput
- **Multi-server deployments** where cache must be shared
- **Session storage** and other latency-sensitive data
- **TTL-managed expiration** handled natively by Redis

### Key Prefixing

All keys are automatically prefixed (default: `marko:cache:`) to prevent collisions with other Redis data. Change it with the `prefix` key in `config/cache-redis.php` (or `CACHE_PREFIX`).

### Atomic Locks

The package also binds `LockStoreInterface` to `Marko\Cache\Redis\Lock\RedisLockStore`, so [atomic locks](/docs/packages/cache/#atomic-locks) work through `LockFactoryInterface` with no extra setup. Its scope is `LockScope::Distributed`. **It is the only bundled lock store that excludes processes across hosts**: every worker that shares the Redis server sees the same lock.

- `acquire()` sends one `SET key owner NX PX ms`, so of any number of clients exactly one gets the lock, and Redis expires it on time. The expiry keeps its milliseconds.
- `release()` runs a Lua compare-and-delete (`EVAL`): the key is deleted only when it still holds this owner's token, so a holder whose lock expired can't free the next owner's lock.
- Lock keys are the cache `prefix` plus `lock:` (for example `marko:cache:lock:video-pipeline:42`), on the connection named by `cache-redis.connection`. They never collide with cache entries, because a [cache key cannot start with `lock:`](/docs/packages/cache/#key-validation). `clear()` removes them along with the cache, because they share the prefix.

## API Reference

Implements all methods from `CacheInterface`. See [`marko/cache`](/docs/packages/cache/) for the full contract.

### Key Methods

| Method | Description |
|---|---|
| `get(string $key, mixed $default = null): mixed` | Retrieve a value, returning `$default` on miss or expiration |
| `set(string $key, mixed $value, ?Duration $ttl = null): bool` | Store a value with optional TTL (falls back to `default_ttl`) |
| `has(string $key): bool` | Check if a non-expired entry exists |
| `delete(string $key): bool` | Remove a single entry |
| `clear(): bool` | Remove all prefixed entries from Redis |
| `getItem(string $key): CacheItemInterface` | Get a `CacheItem` with hit/miss status and expiration metadata |
| `getMultiple(array $keys, mixed $default = null): iterable` | Retrieve multiple values at once |
| `setMultiple(array $values, ?Duration $ttl = null): bool` | Store multiple key-value pairs at once |
| `deleteMultiple(array $keys): bool` | Remove multiple entries at once |
| `increment(string $key, Duration $ttl): int` | Atomically increment an integer counter and apply its TTL in one step; an existing TTL is never reset |
| `add(string $key, mixed $value, ?Duration $ttl = null): bool` | Atomically store a value only if the key is absent (`SET ... NX`); `false` when it exists |
| `remember(string $key, ?Duration $ttl, callable $callback): mixed` | Return the cached value, or compute and store it on a miss (delegates to [`CacheOperations`](/docs/packages/cache/#cacheoperations)) |
| `pull(string $key, mixed $default = null): mixed` | Get a value and delete it (delegates to `CacheOperations`) |
| `forever(string $key, mixed $value): bool` | Store a value with no expiry (delegates to `CacheOperations`) |

### RedisCacheConfig

A [typed config object](/docs/packages/config/#typed-config-objects) for the `cache-redis.*` keys, marked `#[ConfigSection('cache-redis')]`. It is a `readonly` class with public properties:

| Property | Description |
|---|---|
| `string $connection` | The `marko/redis` connection name from `cache-redis.connection` |
| `string $prefix` | The key prefix from `cache-redis.prefix` |

A missing key or a value of the wrong type stops the boot.

`RedisCacheDriver` and `RedisLockStore` each resolve the connection once, in their constructors, through `RedisConnectionFactoryInterface::connection()`. For the connection API see [`marko/redis`](/docs/packages/redis/#api-reference).

### Storage Details

- Values are serialized with PHP's `serialize()`, wrapped in an HMAC-SHA256 envelope, and stored as Redis strings. Reads verify the HMAC before deserializing; tampered or corrupted entries throw `TamperedCacheValueException`.
- The HMAC covers the prefixed Redis key as well as the value, so someone with write access to Redis can't move a validly signed value from one key to another: the moved value throws `TamperedCacheValueException`. Values signed by a release before key binding and [HKDF subkeys](/docs/packages/cache/#cachevaluesigner) throw too, so run `marko cache:clear` when you deploy that upgrade.
- A `null` TTL falls back to `default_ttl` from config (an integer number of seconds). A positive `Duration` uses Redis `SETEX` for native expiration. A zero `Duration` means the entry never expires. A negative `Duration` throws `Marko\Core\Exceptions\InvalidDurationException`. Cache entries store whole seconds, so a fraction rounds up: `1.2` seconds lives 2 seconds. Entries written before the upgrade still load.
- `add()` sends one `SET key envelope NX EX ttl` (no `EX` for a zero `Duration`), writing the same signed envelope as `set()` under the prefixed key. Redis does the check and the write atomically, so of any number of clients exactly one gets `true`.
- `increment()` runs `INCR` and `EXPIRE` together in one Lua script (`EVAL`), so a crash can never leave a counter without an expiry. The TTL is set when the key is created (count reaches `1`), and is restored if the key somehow has none. Subsequent increments do not reset it, so the window stays fixed.
- Counters are plain integers, not signed envelopes, because Redis writes them itself. `get()`, `getItem()` and `getMultiple()` return them as `int`, which is what [`marko/ratelimiter`](/docs/packages/ratelimiter/) relies on. Only values that are entirely an optional `-` followed by digits are read this way. They are never passed to `unserialize()`, and every other value must still carry a valid HMAC.
- `clear()` removes only keys matching the configured prefix --- other Redis data is not affected. It walks the keyspace with `SCAN` in batches rather than `KEYS`, so clearing a large database does not block Redis. Glob characters in the prefix are escaped, so the prefix always matches literally.
- `getItem()` reports `expiresAt()` as the current time from the PSR-20 `ClockInterface` ([`marko/clock`](/docs/packages/clock/)) plus the key's remaining Redis TTL. Redis enforces the expiry itself, so moving a [`FakeClock`](/docs/packages/testing/#fakeclock) changes the reported time but never expires a key. Use [`marko/cache-array`](/docs/packages/cache-array/) to test expiry with a fake clock.

## Related Packages

- [`marko/redis`](/docs/packages/redis/) --- the shared Redis connections this driver uses
- [`marko/cache`](/docs/packages/cache/) --- the cache contracts this driver implements
