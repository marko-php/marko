---
title: Caching
description: Cache data with pluggable backends — file, Redis, or array for testing.
---

Marko's cache system follows the interface/implementation pattern. Code against `CacheInterface`, swap backends by changing the installed driver package.

## Setup

Install one driver:

```bash
# File-based caching (recommended)
composer require marko/cache marko/cache-file

# Redis caching
composer require marko/cache marko/cache-redis
```

The file and Redis drivers sign every value they store, so the app needs an encryption key. Without one, `set()` throws a `TamperedCacheValueException`. Generate a key and write it to `.env` as `ENCRYPTION_KEY`:

```bash
marko encryption:key --write
```

## Basic Usage

```php title="app/blog/src/Service/PostService.php"
<?php

declare(strict_types=1);

namespace App\Blog\Service;

use Marko\Cache\Contracts\CacheInterface;
use Time\Duration;

readonly class PostService
{
    public function __construct(
        private CacheInterface $cache,
    ) {}

    public function getPopularPosts(): array
    {
        $posts = $this->cache->get('posts.popular');

        if ($posts === null) {
            $posts = $this->fetchPopularPostsFromDb();
            $this->cache->set('posts.popular', $posts, ttl: Duration::fromHours(1));
        }

        return $posts;
    }

    public function clearPostCache(): void
    {
        $this->cache->delete('posts.popular');
    }
}
```

## Cache Operations

```php
use Marko\Cache\Contracts\CacheInterface;
use Time\Duration;

// Store a value (the TTL is a Duration; null uses the configured default, a zero Duration never expires)
$this->cache->set('key', $value, ttl: Duration::fromHours(1));

// Retrieve a value (with optional default)
$value = $this->cache->get('key', default: 'fallback');

// Check if a key exists
$this->cache->has('key'); // bool

// Remove a key
$this->cache->delete('key');

// Any characters work in a key; only the prefix "lock:" is reserved
$this->cache->set("user:$userId:profile", $profile);

// Store multiple values
$this->cache->setMultiple(['key1' => $val1, 'key2' => $val2], ttl: Duration::fromHours(1));

// Retrieve multiple values
$values = $this->cache->getMultiple(['key1', 'key2']);

// Clear all cache
$this->cache->clear();
```

## Switching Backends

Each driver package binds `CacheInterface` in its own `module.php`, so changing from file cache to Redis is a Composer swap:

```bash
composer remove marko/cache-file
composer require marko/cache-redis
```

Keep only one cache driver installed: two drivers bind the same interfaces, and the application refuses to boot with a `BindingConflictException`. No application code changes needed.

## Available Backends

| Package | Backend | Best For |
|---|---|---|
| `marko/cache-file` | Local filesystem | Development, single-server |
| `marko/cache-redis` | Redis | Production, multi-server |
| `marko/cache-array` | In-memory array | Values that live for one process |

## Testing

In a test, pass `FakeCache` from [`marko/testing`](/docs/packages/testing/#fakecache) to the class that caches. It keeps values in memory, and its clock lets you test expiry without waiting. Here `SalesReport::today()` stores its result under `sales.today` with a one-hour TTL. Without a TTL, `FakeCache` keeps a value until the test ends:

```php
use Marko\Testing\Fake\FakeCache;
use Marko\Testing\Fake\FakeClock;

$clock = new FakeClock();
$cache = new FakeCache($clock);

$report = new SalesReport(cache: $cache);
$report->today();

$clock->travel('+2 hours');

expect($cache->has('sales.today'))->toBeFalse();
```

In a test that boots your application, put it in place with `$this->database->swap(CacheInterface::class, $cache)`.

## Next Steps

- [Database](/docs/guides/database/) — cache query results
- [Testing](/docs/guides/testing/) — the other fakes, and HTTP and database tests
- [Cache package reference](/docs/packages/cache/) — full API details
