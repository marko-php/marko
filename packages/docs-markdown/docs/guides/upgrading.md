---
title: Upgrading
description: Move an existing Marko application to a newer release --- requirements, code changes and behavior changes for each version.
---

This page lists what to change in an existing application when you move to a newer Marko release, newest release first. All `marko/*` packages share one version number, so upgrade them together. While Marko is in `0.x`, a new minor version can contain breaking changes.

## From 0.16 to 0.17

0.17 requires PHP 8.6 and uses three of its new types in the public API. Most of the work is replacing integers and strings in your own code:

| Change | Affects you if |
|---|---|
| [PHP 8.6 is required](#requirements) | Always |
| [Time values are `Time\Duration`](#time-values-are-durations) | You set cache ttls, queue delays, rate limits, cookie ages, locks or timeouts in code |
| [Sort directions are `SortDirection`](#sort-directions-are-an-enum) | You pass a direction to `orderBy()`, `orderByRaw()`, `sortBy()` or `withSort()` |
| [`#[Cacheable(ttl:)]` is renamed](#cacheable-takes-ttlseconds) | You use `marko/page-cache` |
| [Failed file operations throw](#failed-file-operations-throw) | You check the return value of local filesystem calls |
| [Malformed URLs are refused](#malformed-urls-are-refused) | You sign URLs, send webhooks, use passkeys, or have raw special characters in route paths |
| [Contracts have new signatures](#custom-implementations) | You wrote your own driver, guard, mutex or other implementation |

### What Stays the Same

- **Config keys and environment variables** keep their names, units and integer values. `cache.default_ttl` is still seconds and `session.lifetime` is still minutes.
- **Stored data** still loads: cache entries, locks, sessions, remember-me tokens, queued and failed jobs, and cached pages. There is one exception, for [queued two-factor events](#before-you-deploy).
- **A job's own `$timeout` and `$backoff` properties** are still integer seconds. Do not change them to a `Duration`.
- **CLI options** such as `queue:work --sleep=5` are still whole seconds.
- **`#[RateLimit(decaySeconds: 60)]`** is unchanged, because an attribute argument cannot be a `Duration`.

### Requirements

- **PHP 8.6.0 or later.** PHP 8.5 is no longer supported. Upgrade the CLI, the web server's PHP and your CI.
- **`ext-imagick` built from source**, if you use [`marko/media-imagick`](/docs/packages/media-imagick/). No tagged imagick release supports PHP 8.6 yet, so `pecl install imagick` fails. Build it from the upstream `master` branch, or switch to [`marko/media-gd`](/docs/packages/media-gd/).
- **Guzzle 8**, if you use [`marko/http-guzzle`](/docs/packages/http-guzzle/). Composer cannot install 0.17 while another package holds Guzzle at version 7. Run `composer why guzzlehttp/guzzle` to find it.
- **Predis 3**, if you use [`marko/redis`](/docs/packages/redis/) or [`marko/queue-redis`](/docs/packages/queue-redis/). 0.16.1 already requires it, so this is new only if you come from 0.16.0. It matters only for code that calls the Predis client directly.

### Before You Deploy

**Queued two-factor events.** If you have an async observer for `TwoFactorLockedOutEvent`, let the queue drain before you deploy. An event queued by 0.16 fails when the observer reads its lockout time on 0.17.

**Discovery cache.** If you use the [discovery cache](/docs/packages/core/#discovery-cache), run `marko discovery:cache` as part of the deploy. A cache built by the old release is stale, and a stale cache stops the boot.

**Long-running processes.** Restart queue workers, `schedule:work` and the SSE server, so that they run the new code on PHP 8.6.

**Open-file limit.** If you run the [`marko/broadcasting-amphp`](/docs/packages/broadcasting-amphp/) server, check `ulimit -n`. PHP 8.6 lifts the old cap of about 1,000 connections, so the process open-file limit is now the ceiling. The server warns at startup when `max_connections` is too high for it. See [Open-File Limit](/docs/packages/broadcasting-amphp/#open-file-limit).

### Update the Packages

Raise the PHP constraint in your `composer.json` to `^8.6.0`, along with any `marko/*` constraint that pins an older version. If you set `config.platform.php`, raise that too. Then update on PHP 8.6:

```bash
composer update "marko/*" --with-all-dependencies
```

Run your static analysis next, if you have it. PHPStan reports most of the type changes below. After that, run your tests.

### Time Values Are Durations

Time arguments and return values in the API are now PHP 8.6's native `Time\Duration` instead of integers. Passing an integer throws a `TypeError`:

```php
use Time\Duration;

// Before
$cache->set('stats', $stats, 600);
$queue->later(300, new SendDigest());

// After
$cache->set('stats', $stats, Duration::fromMinutes(10));
$queue->later(Duration::fromMinutes(5), new SendDigest());
```

The largest unit is the hour, so write 30 days as `Duration::fromHours(24 * 30)`. A `Duration` also cannot be a constant, a property default or an attribute argument. Keep an integer there and convert it where you use it.

The `TypeError` appears only when the line runs. A `$this->release(30)` inside a job's `handle()` passes every check until that job is released, so search for the calls instead of waiting for them to fail:

```bash
grep -rnE "(->|::)(set|setMultiple|add|increment|remember|later|release|attempt|block|create|withoutOverlapping|temporaryUrl|tooManyRequests|acquire|verify)\(" app modules tests
grep -rnE "uniqueFor\(|maxAge|new (WorkerOptions|SseStream|CachePolicy|LoginThrottle|RememberTokenManager|CurlSsrTransport)\(" app modules tests
```

#### Calls to change

| Package | Before | After |
|---|---|---|
| `cache` | `$cache->set($key, $value, 3600)` | `$cache->set($key, $value, Duration::fromHours(1))` |
| `cache` | `$cache->set($key, $value, 0)` | `$cache->forever($key, $value)` |
| `cache` | `$cache->remember($key, 300, $callback)` | `$cache->remember($key, Duration::fromMinutes(5), $callback)` |
| `cache` | `$cache->increment($key, 60)` | `$cache->increment($key, Duration::fromSeconds(60))` |
| `cache` | `$locks->create('name', seconds: 120)` | `$locks->create('name', expiresAfter: Duration::fromMinutes(2))` |
| `cache` | `$lock->block(waitSeconds: 5)` | `$lock->block(wait: Duration::fromSeconds(5))` |
| `queue` | `$queue->later(300, $job)` | `$queue->later(Duration::fromMinutes(5), $job)` |
| `queue` | `$this->release(30)` in a job | `$this->release(Duration::fromSeconds(30))` |
| `queue` | `uniqueFor(): int` in a job | `uniqueFor(): Duration` |
| `queue` | `new WorkerOptions(timeout: 60)` | `new WorkerOptions(timeout: Duration::fromSeconds(60))` |
| `ratelimiter` | `$limiter->attempt($key, 5, decaySeconds: 300)` | `$limiter->attempt($key, 5, decay: Duration::fromMinutes(5))` |
| `routing` | `new Cookie(name: 'a', maxAge: 3600)` | `new Cookie(name: 'a', maxAge: Duration::fromHours(1))` |
| `routing` | `HttpException::tooManyRequests(60)` | `HttpException::tooManyRequests(Duration::fromSeconds(60))` |
| `scheduler` | `->withoutOverlapping(90)` (minutes) | `->withoutOverlapping(Duration::fromMinutes(90))` |
| `authentication` | `$cookieJar->set($name, $value, minutes: 60)` | `$cookieJar->set($name, $value, lifetime: Duration::fromMinutes(60))` |
| `authentication` | `new RememberTokenManager($clock, lifetimeMinutes: 60)` | `new RememberTokenManager($clock, lifetime: Duration::fromMinutes(60))` |
| `authentication` | `new LoginThrottle(..., decaySeconds: 60, lockoutSeconds: 60, maxLockoutSeconds: 3600)` | `new LoginThrottle(..., decay: $decay, lockout: $lockout, maxLockout: $maxLockout)` |
| `webhook` | `$verifier->verify(..., 300, $id)` | `$verifier->verify(..., Duration::fromMinutes(5), $id)` |
| `page-cache` | `new CachePolicy(ttl: 600, tags: [])` | `new CachePolicy(ttl: Duration::fromMinutes(10), tags: [])` |
| `sse` | `new SseStream(heartbeatInterval: 15, timeout: 300)` | `new SseStream(heartbeatInterval: Duration::fromSeconds(15), timeout: Duration::fromMinutes(5))` |
| `sse` | `$limiter->acquire(360)` | `$limiter->acquire(Duration::fromMinutes(6))` |
| `filesystem-s3` | `$s3->temporaryUrl($path, 7200)` | `$s3->temporaryUrl($path, Duration::fromHours(2))` |
| `inertia` | `new CurlSsrTransport(timeoutSeconds: 5, connectTimeoutSeconds: 1)` | `new CurlSsrTransport(timeout: Duration::fromSeconds(5), connectTimeout: Duration::fromSeconds(1))` |
| `mail-smtp` | `$transport->connect($host, 587, 'tls', 10)` | `$transport->connect($host, 587, 'tls', Duration::fromSeconds(10))` |

The time arguments of `AmphpBroadcastingConfig`, `AmphpSseServer::stop()`, `MercureConfig`, `PusherConfig`, `SseConnectionLimiter` and `DatabaseQueue` change in the same way. This matters only if you construct or call them yourself.

#### Return values to change

These methods and properties returned an integer and now hold a `Duration`:

| Package | Same name, new type | Renamed |
|---|---|---|
| `cache` | `CacheConfig::defaultTtl()` | |
| `session` | `SessionConfig::lifetime()` | |
| `ratelimiter` | `RateLimitResult::retryAfter()` | `RateLimiterConfig::defaultDecaySeconds()` is `defaultDecay()` |
| `routing` | `Cookie::maxAge()` | |
| `queue` | `QueueConfig::retryAfter()`, `timeout()` and each value of `queueRetryAfters()`; `RetryPolicy::backoffFor()`; `RetryDecision::$delay` | |
| `queue-redis` | `RedisQueueConfig::blockFor()` | |
| `scheduler` | | `ScheduledTask::getOverlapExpiresAfterMinutes()` is `getOverlapExpiresAfter()` |
| `webhook` | `WebhookConfig::$timeout`, `$retryDelay`, `$timestampTolerance` | |
| `page-cache` | `PageCacheConfig::defaultTtl()`, `CachePolicy::$ttl` | |
| `sse` | `SseStream::timeout()`, `SseConnectionLimiter::retryAfter()` | |
| `mail-smtp` | `SmtpConfig::timeout()` | |
| `authentication` | `getRetryAfter()` on the "too many attempts" exceptions, `AuthConfig::rememberLifetime()` | `RememberTokenManager::lifetimeMinutes()` is `lifetime()`, `minutesUntil()` is `timeUntil()` |
| `authentication-two-factor` | `TooManyTwoFactorAttemptsException::getRetryAfter()` | `TwoFactorLockedOutEvent::$lockoutSeconds` is `$lockout`, `getLockoutSeconds()` is `getLockout()` |
| `authentication-passkey` | `TooManyPasskeyAttemptsException::getRetryAfter()` | |

The other time getters on `AuthConfig`, `TwoFactorConfig` and `PasskeyConfig` drop `Seconds` from their names, for example `passwordResetExpireSeconds()` is now `passwordResetExpire()`.

Use [`Durations`](/docs/packages/core/#working-with-durations) to get a number or a readable text:

```php
use Marko\Core\Time\Durations;

$retryAfter = $exception->getRetryAfter();

Durations::toSeconds($retryAfter); // 45, a fraction rounds up
Durations::describe($retryAfter);  // "45 seconds"
```

> **Check comparisons and casts by hand.** Arithmetic or string interpolation with a `Duration` throws, but `$retryAfter > 30` and `(int) $retryAfter` do not. PHP only raises a notice or warning and gives a wrong result. Compare with another `Duration`, as in `$retryAfter > Duration::fromSeconds(30)`, or convert first.

#### Negative values throw

A negative time now throws `InvalidDurationException`, whether it comes from your code or from config. Before, a negative cache ttl meant "no expiry". If you relied on that, use `$cache->forever()`, or `0` for `cache.default_ttl`.

### Sort Directions Are an Enum

`orderBy()`, `orderByRaw()`, `EntityCollection::sortBy()` and `SearchCriteria` take PHP's global `SortDirection` enum:

| Before | After |
|---|---|
| `->orderBy('created_at', 'DESC')` | `->orderBy('created_at', SortDirection::Descending)` |
| `->orderByRaw('LENGTH(name)', 'DESC')` | `->orderByRaw('LENGTH(name)', SortDirection::Descending)` |
| `$collection->sortBy('name', descending: true)` | `$collection->sortBy('name', SortDirection::Descending)` |
| `$criteria->withSort('name', 'desc')` | `$criteria->withSort('name', SortDirection::Descending)` |
| `new SearchCriteria(sortDirection: 'desc')` | `new SearchCriteria(sortDirection: SortDirection::Descending)` |

Calls that use the default direction need no change. Add `use SortDirection;` in a namespaced file.

A direction that comes from a request needs a mapping of your own:

```php
use SortDirection;

$direction = match ($request->query('sort')) {
    'asc' => SortDirection::Ascending,
    'desc' => SortDirection::Descending,
};
```

PHP throws `UnhandledMatchError` for any other value, including a missing one. Add a `default` arm if you want a fallback.

Before, an unknown string such as `'descending'` silently sorted ascending in the query builder. If a list changes its order after the upgrade, its old call probably had such a typo.

`SearchException::invalidSortDirection()` is removed.

### Cacheable Takes ttlSeconds

The attribute argument in `marko/page-cache` now names its unit. The value is still an integer:

```php
// Before
#[Cacheable(ttl: 3600)]

// After
#[Cacheable(ttlSeconds: 3600)]
```

The old name throws an `Error` when the attribute is read.

### Failed File Operations Throw

Several file operations used to return `false`, raise a PHP warning or skip the file. They now throw, with the operating system's reason in the message.

**Local disks.** `delete()`, `copy()`, `move()`, `makeDirectory()` and `deleteDirectory()` in `marko/filesystem-local` throw `PermissionException` when the operation fails, and never return `false`. Other drivers, such as `marko/filesystem-s3`, are unchanged, so keep the check of the return value as well if your code can run on one of them. For a local disk, replace the check with a `catch`:

```php
use Marko\Filesystem\Exceptions\PermissionException;

// Before
if (!$filesystem->delete('reports/old.csv')) {
    $logger->warning('Could not delete the report');
}

// After
try {
    $filesystem->delete('reports/old.csv');
} catch (PermissionException $e) {
    $logger->warning('Could not delete the report', ['exception' => $e]);
}
```

- `copy()` and `move()` throw `FileNotFoundException` when the source disappears during the call.
- `deleteDirectory()` stops at the first entry it cannot remove.
- `read()` on a directory throws `FilesystemException` instead of returning an empty string.
- `MediaManager::delete()` throws when it cannot delete the local file, and keeps the database row.

**Discovery.** A module directory, `composer.json` or PHP source file that exists but cannot be read throws `ModuleException`. Before, Marko skipped it, so a route or an observer could go missing with no message. If the boot fails after the upgrade, fix the permissions of the file named in the exception.

**Other operations that now throw:**

| Operation | Exception |
|---|---|
| `marko discovery:clear` cannot delete the cache | `DiscoveryCacheException` |
| `marko/session-file` cannot create the session directory | `SessionWriteException` |
| `marko/docs-fts` cannot create the index directory | `DocsException` |

Exception messages no longer start with the PHP function name: `Failed to open stream: Is a directory` instead of `file_put_contents(): Failed to open stream: Is a directory`. Some messages about times are reworded too, for example "90 seconds" instead of "90s". Update any test or log filter that matches the old text.

### Malformed URLs Are Refused

Marko now parses URLs with PHP's `Uri` extension instead of `parse_url()`, which let malformed URLs through. Well-formed URLs behave as before, and generated URLs and signatures do not change.

**Route paths.** `route()` throws `UrlGenerationException` when the route's static path contains a raw space, a non-ASCII character, `"`, `<`, `>`, `^`, a backtick, `\` or `#`, or starts with `//`. Browsers rewrite these characters, so such a generated link never matched its route. Write them percent-encoded in the attribute:

```php
// Before
#[Get('/café', name: 'cafe')]

// After
#[Get('/caf%C3%A9', name: 'cafe')]
```

**Other packages:**

| Package | Now refused |
|---|---|
| `routing` | `sign()` refuses a non-ASCII host, a control character, a malformed port, and a scheme without a host such as `mailto:` |
| `webhook` | Control characters, empty host labels (`a..b`), a label that starts with a hyphen, two `@` in the host part, malformed ports |
| `http-guzzle` | With `resolve_to`, any host that is not a plain DNS name or an IP address. Write international names as punycode |
| `authentication-passkey` | An allowed origin with a non-ASCII letter, space, backslash or <code>&#124;</code> in its host, or a malformed port |
| `validation` | The `url` rule fails a host that ends in a number but is not an IPv4 address, and a malformed port |
| `broadcasting-mercure` | A public URL that is neither an `http(s)` URL nor a path |
| `testing` | `TestClient` throws for a URL it cannot read, such as `localhost:8000/x` without a scheme |

The hyphen rule in `webhook` and the host rule in `http-guzzle` are already in 0.16.1.

In `marko/forms`, a malformed `Referer` or `Host` header can now lead to a different redirect after a failed submission. The target is always a local path.

### Other Behavior Changes

- **Guzzle options are checked more strictly.** An option value that Guzzle 8 rejects, such as a header value that is not a string, throws `InvalidRequestOptionException`. Custom HTTP methods are sent in upper case.
- **Queue retries wait at most 24 hours** when neither the job nor `queue.backoff` sets a backoff. This affects jobs that reach 14 attempts or more. Webhook retries have the same cap, unless `webhook.retry_delay` is longer.
- **`max_per_page` must be at least 1** in the `pagination` and `search` config. A lower value throws `PaginationException` or `SearchException`. Before, it turned every page size into 1.
- **`purgeUrl()` in `marko/page-cache-file`** also finds the page when you pass its path unencoded, such as `/café`. It returns `false` for a URL whose host cannot be read.
- **`queue:work --sleep` refuses a negative value** when the command starts.
- **Remember-me tokens and verification links last exactly the configured time** across a daylight saving change. Nothing changes if your app clock uses UTC.

### Custom Implementations

If you implement or extend one of these, change its signature to match. PHP stops with a fatal error when it loads a class with the old one.

| Contract | New signature |
|---|---|
| `CacheInterface` | `set(string $key, mixed $value, ?Duration $ttl = null): bool` |
| | `setMultiple(array $values, ?Duration $ttl = null): bool` |
| | `add(string $key, mixed $value, ?Duration $ttl = null): bool` |
| | `increment(string $key, Duration $ttl): int` |
| | `remember(string $key, ?Duration $ttl, callable $callback): mixed` |
| `LockFactoryInterface` | `create(string $name, Duration $expiresAfter): LockInterface` |
| `LockInterface` | `block(Duration $wait): void` |
| `LockStoreInterface` | `acquire(string $name, string $owner, Duration $expiresAfter): bool` |
| `QueueInterface` | `later(Duration $delay, JobInterface $job, ?string $queue = null): PushResult` |
| | `release(JobInterface $job, ?Duration $delay = null): bool` |
| `JobInterface` | `release(?Duration $delay = null): void` |
| `UniqueJobInterface` | `uniqueFor(): Duration` |
| `WorkerInterface` | `work()` takes `?Duration $sleep = null`, where null pauses 3 seconds |
| `ProcessControlInterface` | `startTimer(Duration $after, Closure $onTimeout): void` |
| `RateLimiterInterface` | `attempt(string $key, int $maxAttempts, Duration $decay): RateLimitResult` |
| `CookieJarInterface` | `set(string $name, string $value, ?Duration $lifetime = null): void` |
| `TaskMutexInterface` | `acquire(string $name, Duration $expiresAfter): bool` |
| `BackgroundCommandLauncherInterface` | `launch()` takes `?Duration $mutexExpiresAfter` as its last argument |
| `WebhookReplayGuardInterface` | `claim(string $webhookId, Duration $ttl): bool` |
| `SocketInterface` (`mail-smtp`) | `connect(string $host, int $port, ?string $encryption = null, ?Duration $timeout = null): void` |
| `QueryBuilderInterface` | `orderBy(string $column, SortDirection $direction = SortDirection::Ascending): static` |
| | `orderByRaw(string $expression, SortDirection $direction = SortDirection::Ascending): static` |

- **Plugins** on these methods need the same parameter types. A `#[Before]` plugin on `later()` takes `Duration $delay`.
- **Session handlers** read `SessionConfig::lifetime()` as a `Duration`. Replace `$sessionConfig->lifetime() * 60` with `Durations::toSeconds($sessionConfig->lifetime())`.
- **Page cache drivers** read `CachePolicy::$ttl` as a `Duration`. Zero still means the default ttl.
- **HTTP client drivers** (`HttpClientInterface`) receive a float such as `30.0` as the `timeout` option from the webhook, Mercure and Pusher packages. It was an integer.
- **Query builders and search drivers** can turn the enum into `ASC` or `DESC` with `SortDirectionConverter::toSql()` from `marko/database`.
- **Subclasses of `AmphpSseServer`** return a `Duration` from `idleConnectionTimeout()` and `streamTimeout()`. **Subclasses of `Worker`** take a `Duration` in `pause()`.

In tests, `FakeQueue` records each delay as a `Duration`, and `FakeCookieJar::set()` takes one.

## Related Links

- [Release notes](https://github.com/marko-php/marko/releases)
- [Working with Durations](/docs/packages/core/#working-with-durations)
- [Caching](/docs/guides/caching/)
- [Queues](/docs/guides/queues/)
- [Database](/docs/guides/database/)
- [File Storage](/docs/guides/file-storage/)
- [Installation](/docs/getting-started/installation/)
