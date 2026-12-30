---
title: marko/ratelimiter
description: Cache-backed rate limiter with route middleware — per-route limits via an attribute, IPv6 /64 bucketing, proxy-aware client addresses and automatic Retry-After headers.
---

Cache-backed rate limiter with route middleware --- set limits per route with `#[RateLimit]`, throttle by client IP (or any identity you choose), and send `Retry-After` headers automatically. Rate limiting uses the [cache](/docs/packages/cache/) layer to count attempts per key with atomic increments, so it works with every cache driver, including [`marko/cache-redis`](/docs/packages/cache-redis/). When a limit is exceeded, the middleware returns a JSON 429 response. Every response includes `X-RateLimit-Limit` and `X-RateLimit-Remaining` headers so clients can throttle themselves.

## Installation

```bash
composer require marko/ratelimiter
```

Requires [`marko/cache`](/docs/packages/cache/) and one of its drivers, such as [`marko/cache-file`](/docs/packages/cache-file/) or [`marko/cache-redis`](/docs/packages/cache-redis/), for the storage backend and [`marko/routing`](/docs/packages/routing/) for the middleware.

## Configuration

Publish the default config and add it to your project:

```php title="config/ratelimiter.php"
<?php

declare(strict_types=1);

return [
    'default_max_attempts' => 60,
    'default_decay_seconds' => 60,
    'ipv6_prefix' => 64,
];
```

| Key | Default | Description |
|---|---|---|
| `default_max_attempts` | `60` | Requests allowed per window on a route without a `#[RateLimit]` attribute, or whose attribute leaves `maxAttempts` unset. |
| `default_decay_seconds` | `60` | Window length in seconds on a route without a `#[RateLimit]` attribute, or whose attribute leaves `decaySeconds` unset. |
| `ipv6_prefix` | `64` | Network prefix length (1--128) IPv6 clients are bucketed by. `128` keys by the full address. |

Behind a reverse proxy, list the proxy in `routing.trusted_proxies`. That one setting is shared by every package, see [Behind a Proxy](/docs/packages/routing/#behind-a-proxy). The app does not boot while `ratelimiter.trusted_proxies` still lists a proxy, and the error names the new key.

## Usage

### Route Middleware

Apply `RateLimitMiddleware` to the routes that need throttling. With no other settings, each route allows `default_max_attempts` requests per `default_decay_seconds` window for each client:

```php title="app/api/src/Controller/ApiController.php"
<?php

declare(strict_types=1);

namespace App\Api\Controller;

use Marko\RateLimiter\Middleware\RateLimitMiddleware;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Middleware;
use Marko\Routing\Http\Response;

class ApiController
{
    #[Get('/api/data')]
    #[Middleware(RateLimitMiddleware::class)]
    public function index(): Response
    {
        return new Response('OK');
    }
}
```

Each route keeps its own counter: the bucket key is `{controller}::{action}|{client}`. Login attempts and API reads no longer share one budget.

### Per-Route Limits

Add `#[RateLimit]` to a controller class or method to set that route's limits. A method attribute wins over a class attribute. Any value the attribute leaves unset falls back to config:

```php title="app/web/src/Controller/AccountController.php"
<?php

declare(strict_types=1);

namespace App\Web\Controller;

use Marko\RateLimiter\Attributes\RateLimit;
use Marko\RateLimiter\Middleware\RateLimitMiddleware;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Middleware;
use Marko\Routing\Attributes\Post;
use Marko\Routing\Http\Response;

#[Middleware(RateLimitMiddleware::class)]
#[RateLimit(maxAttempts: 600, decaySeconds: 60)]
class AccountController
{
    #[Get('/api/account')]
    public function show(): Response
    {
        return new Response('OK');
    }

    #[Post('/login')]
    #[RateLimit(maxAttempts: 5, decaySeconds: 60, name: 'login')]
    public function login(): Response
    {
        return new Response('OK');
    }
}
```

`#[RateLimit]` is resolved across the controller's class hierarchy, so a subclass (a `#[Preference]` route override or a child of an abstract base) keeps the parent's limits. The method-level attribute from the nearest class (child first) that declares the action with it wins. Otherwise the class-level attribute from the nearest class carrying it applies. A method-level attribute always beats a class-level one, even a class-level one on the child. Upgrade note: a subclass that previously dropped a parent's `#[RateLimit]` is now throttled by it.

Give routes the same `name` to make them share one counter (for example, login and password reset). Without a name, each controller action gets its own counter. Setting `maxAttempts` or `decaySeconds` below 1, or `name` to an empty string, throws a `RateLimitException`.

### Client Identity

The middleware asks `RateLimitKeyResolverInterface` who the request belongs to. The default binding, `ClientIpKeyResolver`, returns the real client IP through `ClientIpResolver`, which is `Request::ip()`. The address that connected (`REMOTE_ADDR`) is used directly unless it is listed in `routing.trusted_proxies`. In that case the visitor's address from the forwarded headers is used instead, see [Behind a Proxy](/docs/packages/routing/#behind-a-proxy). IPv4 and IPv6 clients are both supported. A hop that can't be parsed stops the walk and the peer address (`REMOTE_ADDR`) is used, rather than trusting a client-supplied hop before it.

IPv6 clients are limited per network, not per address. One subscriber is usually handed a whole `/64`, so keying by the full address would let a single client rotate through 2^64 fresh buckets. `ClientIpKeyResolver` masks IPv6 addresses to `ratelimiter.ipv6_prefix` bits (`2001:db8:aa:bb::1` and `2001:db8:aa:bb:dead:beef::7` both become `2001:db8:aa:bb::/64`). IPv4 clients, including IPv4-mapped IPv6 addresses such as `::ffff:203.0.113.9`, are keyed by their full IPv4 address.

Behind a cloud load balancer whose addresses change, trust its subnet with a CIDR range:

```php title="config/routing.php"
'trusted_proxies' => ['10.0.0.0/8', 'fd00::/8'],
```

To limit routes by user instead of IP, pass your own resolver to the middleware in your module's `module.php`:

```php title="app/myapp/module.php"
<?php

declare(strict_types=1);

use App\MyApp\RateLimit\UserKeyResolver;
use Marko\Core\Container\ContainerInterface;
use Marko\RateLimiter\Contracts\RateLimitKeyResolverInterface;
use Marko\RateLimiter\Middleware\RateLimitMiddleware;

return [
    'arguments' => [
        RateLimitMiddleware::class => [
            'rateLimitKeyResolver' => fn (ContainerInterface $container): RateLimitKeyResolverInterface => $container
                ->get(UserKeyResolver::class),
        ],
    ],
];
```

Don't bind a resolver that injects `AuthManager` to `RateLimitKeyResolverInterface` itself. `AuthManager`'s login throttle uses that binding, so building either one throws a `CircularDependencyException`, and login throttling should keep counting by client IP.

```php title="app/myapp/src/RateLimit/UserKeyResolver.php"
<?php

declare(strict_types=1);

namespace App\Myapp\RateLimit;

use Marko\Authentication\AuthManager;
use Marko\RateLimiter\ClientIpKeyResolver;
use Marko\RateLimiter\Contracts\RateLimitKeyResolverInterface;
use Marko\Routing\Http\Request;

readonly class UserKeyResolver implements RateLimitKeyResolverInterface
{
    public function __construct(
        private AuthManager $authManager,
        private ClientIpKeyResolver $clientIpKeyResolver,
    ) {}

    public function resolve(
        Request $request,
    ): string {
        $id = $this->authManager->id();

        return $id !== null ? "user:$id" : 'ip:' . $this->clientIpKeyResolver->resolve($request);
    }
}
```

### The 429 Response

When a client exceeds its limit, the next handler is not called and the middleware returns:

```http
HTTP/1.1 429 Too Many Requests
Content-Type: application/json
Retry-After: 42
X-RateLimit-Limit: 5
X-RateLimit-Remaining: 0

{"message":"Too Many Requests"}
```

### Using the Rate Limiter Directly

For custom throttling logic, inject `RateLimiterInterface`. Keys can be any string, such as an email address, an IPv6 address or a route name. The limiter hashes them, so a long key stays short and an email address never appears in the cache:

```php
use Marko\RateLimiter\Contracts\RateLimiterInterface;
use Time\Duration;

public function __construct(
    private readonly RateLimiterInterface $rateLimiter,
) {}

public function processLogin(
    string $email,
): void {
    $result = $this->rateLimiter->attempt(
        "login:$email",
        5,
        Duration::fromMinutes(5),
    );

    if (!$result->allowed()) {
        // Too many attempts, retry after $result->retryAfter() (a Duration)
    }
}
```

The window length and `RateLimitResult::retryAfter()` are PHP 8.6 `Time\Duration` values, not numbers of seconds. A negative `Duration` throws `Marko\Core\Exceptions\InvalidDurationException`. The `ratelimiter.default_decay_seconds` config key and `#[RateLimit(decaySeconds: ...)]` stay integer seconds, and the `Retry-After` header stays whole seconds, rounded up.

Coming from 0.16? See [Time Values Are Durations](/docs/guides/upgrading/0-17/#time-values-are-durations) in the upgrade guide.

### Checking Without Incrementing

Check if a key is rate-limited without consuming an attempt:

```php
if ($this->rateLimiter->tooManyAttempts('api:' . $ip, 60)) {
    // Already rate-limited
}
```

### Clearing Rate Limits

Reset the counter for a key --- for example, after a successful login:

```php
$this->rateLimiter->clear("login:$email");
```

### Testing with a Frozen Clock

`RateLimiter` reads the current time through the PSR-20 `ClockInterface` from [`marko/clock`](/docs/packages/clock/) to compute `retryAfter()`: the counter's expiry, as reported by the cache, minus the current time. In tests, give a [`FakeRateLimiter`](/docs/packages/testing/#fakeratelimiter) from `marko/testing` a [`FakeClock`](/docs/packages/testing/#fakeclock), then move the clock to check Retry-After and the window reset without `sleep()`:

```php
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeRateLimiter;
use Time\Duration;

it('counts retry after down and then resets the window', function (): void {
    $clock = new FakeClock('2026-01-01 12:00:00 UTC');
    $rateLimiter = new FakeRateLimiter($clock);

    $rateLimiter->attempt('login:ada@example.com', 1, Duration::fromSeconds(60));
    $clock->travel('+20 seconds');
    expect($rateLimiter->attempt('login:ada@example.com', 1, Duration::fromSeconds(60))->retryAfter())
        ->toEqual(Duration::fromSeconds(40));

    $clock->travel('+41 seconds');
    expect($rateLimiter->attempt('login:ada@example.com', 1, Duration::fromSeconds(60))->allowed())->toBeTrue();
});
```

The fake runs the real `RateLimiter` over an in-memory cache on the same clock, so it needs no cache driver. With the real limiter and [`marko/cache-redis`](/docs/packages/cache-redis/), Redis expires counters on the server, so a fake clock can't reset the window.

### Testing With a Fake

To test code that takes a `RateLimiterInterface`, pass it a `FakeRateLimiter`. `limit()` makes it refuse a key, and `assertAttempted()` checks what the code tried:

```php
use Marko\Testing\Fake\FakeRateLimiter;
use Time\Duration;

$rateLimiter = new FakeRateLimiter();
$rateLimiter->limit('login:ada@example.com', Duration::fromSeconds(30));

// ... the code under test

$rateLimiter->assertAttempted('login:ada@example.com', 1);
```

## Customization

Replace `RateLimiter` via [Preferences](/docs/packages/core/) to change the counting strategy:

```php title="app/web/src/RateLimit/SlidingWindowRateLimiter.php"
<?php

declare(strict_types=1);

namespace App\Web\RateLimit;

use Marko\Core\Attributes\Preference;
use Marko\RateLimiter\RateLimiter;
use Marko\RateLimiter\RateLimitResult;
use Time\Duration;

#[Preference(replaces: RateLimiter::class)]
readonly class SlidingWindowRateLimiter extends RateLimiter
{
    public function attempt(
        string $key,
        int $maxAttempts,
        Duration $decay,
    ): RateLimitResult {
        // Custom sliding window logic
    }
}
```

To change who a request is limited as, supply your own `RateLimitKeyResolverInterface` (see [Client Identity](#client-identity)).

## API Reference

### RateLimiterInterface

```php
use Time\Duration;

public function attempt(
    string $key,
    int $maxAttempts,
    Duration $decay,
): RateLimitResult;
public function tooManyAttempts(
    string $key,
    int $maxAttempts,
): bool;
public function clear(string $key): void;
```

`attempt()` fails closed: when the cache can't count the attempt (for example, an unwritable or full file cache directory), the driver's `CacheException` propagates instead of the request being allowed.

### RateLimitResult

```php
use Time\Duration;

public function allowed(): bool;
public function remaining(): int;
public function retryAfter(): ?Duration;
```

`retryAfter()` is `null` when the attempt was allowed. The constructor takes the same `?Duration`.

### RateLimit (attribute)

Targets classes and methods.

```php
use Marko\RateLimiter\Attributes\RateLimit;

public function __construct(
    ?int $maxAttempts = null,
    ?int $decaySeconds = null,
    ?string $name = null,
);
```

| Parameter | Description |
|-----------|-------------|
| `$maxAttempts` | Requests allowed per window. `null` uses `ratelimiter.default_max_attempts`. |
| `$decaySeconds` | Window length in seconds. `null` uses `ratelimiter.default_decay_seconds`. |
| `$name` | Bucket name. Routes with the same name share a counter. `null` uses `{controller}::{action}`. |

### RateLimitKeyResolverInterface

```php
use Marko\RateLimiter\Contracts\RateLimitKeyResolverInterface;

public function resolve(Request $request): string;
```

Bound to `ClientIpKeyResolver` by default, which returns the client IP from `ClientIpResolver`, with IPv6 addresses masked to `ratelimiter.ipv6_prefix` bits (for example `2001:db8:aa:bb::/64`). An `ipv6_prefix` outside 1--128 throws `ClientIpException` at boot.

### ClientIpResolver

Returns the client IP of a request: `Request::ip()`, which respects `routing.trusted_proxies` (exact addresses and CIDR ranges). It returns the full address; use `ClientIpKeyResolver` for a rate-limit key that buckets IPv6 networks. When `REMOTE_ADDR` is not a trusted proxy, forwarded headers are ignored entirely, which prevents header forgery. When it is, the right-most hop that is not a trusted proxy is returned. The class has no constructor parameters and reads no config.

```php
use Marko\RateLimiter\ClientIpResolver;

public function resolve(Request $request): string;
```

Throws `ClientIpException` if the request has no address. A wrong `routing.trusted_proxies` entry throws `TrustedProxyException` from the router, on the first request that carries a forwarded header.

### RateLimiterConfig

A [typed config object](/docs/packages/config/#typed-config-objects) for the `ratelimiter.*` keys, marked `#[ConfigSection('ratelimiter')]`. It is a `readonly` class with public properties:

| Property | Description |
|---|---|
| `int $defaultMaxAttempts` | `ratelimiter.default_max_attempts` |
| `Duration $defaultDecay` | `ratelimiter.default_decay_seconds` as a `Duration`. The config key stays an int in seconds |
| `int $ipv6Prefix` | `ratelimiter.ipv6_prefix` |

A missing key, a value of the wrong type, and an `ipv6_prefix` outside 1--128 stop the boot, so a bad value never reaches the first request.

### RateLimitMiddleware

```php
public function handle(
    Request $request,
    callable $next,
): Response;
```

Constructor parameters (autowired; there are no scalar settings, so limits come from `#[RateLimit]` and config):

| Parameter | Type | Description |
|-----------|------|-------------|
| `$rateLimiter` | `RateLimiterInterface` | Counts attempts |
| `$rateLimitKeyResolver` | `RateLimitKeyResolverInterface` | Resolves the client identity |
| `$rateLimiterConfig` | `RateLimiterConfig` | Supplies default limits |

## Related Packages

- [`marko/cache`](/docs/packages/cache/) --- the storage contract the limiter counts with
- [`marko/cache-redis`](/docs/packages/cache-redis/) --- shared counters across servers
