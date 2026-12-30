---
title: marko/debugbar
description: Development debugbar and request profiler for Marko apps with collectors for requests, responses, timing, memory, messages, database queries, logs, views, and Inertia payloads.
---

Development debugbar and request profiler for the Marko Framework. Auto-injects a toolbar into HTML responses and stores a snapshot for every request, with collectors for request data, response, timing, memory, messages, database queries, logs, rendered views, Inertia payloads, and (opt-in) configuration. Inspired by `fruitcake/laravel-debugbar`, but built around Marko's module, plugin, and response lifecycle.

> Use this package only in development. Debugbars expose application internals by design. As a safety net, the debugbar refuses to run when the app environment is production (see [Production hard-stop](#production-hard-stop)).

## Installation

```bash
composer require marko/debugbar --dev
```

The package auto-registers as a Marko module. By default it enables itself when `APP_DEBUG=true` and the app environment (`MARKO_ENV`/`APP_ENV`) is not production.

## Configuration

Configure via `config/debugbar.php`. The package ships defaults; an app-level `config/debugbar.php` can override them.

```php title="config/debugbar.php"
<?php

declare(strict_types=1);

use Marko\Config\Env;
use Marko\Config\Range;

return [
    'enabled' => Env::bool('DEBUGBAR_ENABLED', Env::bool('APP_DEBUG', false)),
    'allow_production' => Env::bool('DEBUGBAR_ALLOW_PRODUCTION', false),
    'inject' => Env::bool('DEBUGBAR_INJECT', true),
    'capture_cli' => Env::bool('DEBUGBAR_CAPTURE_CLI', false),
    'theme' => Env::string('DEBUGBAR_THEME', 'auto'),
    'route' => [
        'open' => Env::bool('DEBUGBAR_ROUTE_OPEN', false),
        'allowed_ips' => ['127.0.0.1', '::1'],
        'allowed_hosts' => ['*.localhost'],
    ],
    'storage' => [
        'enabled' => Env::bool('DEBUGBAR_STORAGE_ENABLED', true),
        'path' => Env::string('DEBUGBAR_STORAGE_PATH', 'storage/debugbar'),
        'max_files' => Env::int('DEBUGBAR_STORAGE_MAX_FILES', 100, Range::atLeast(0)),
    ],
    'collectors' => [
        'messages' => Env::bool('DEBUGBAR_COLLECTORS_MESSAGES', true),
        'time' => Env::bool('DEBUGBAR_COLLECTORS_TIME', true),
        'memory' => Env::bool('DEBUGBAR_COLLECTORS_MEMORY', true),
        'request' => Env::bool('DEBUGBAR_COLLECTORS_REQUEST', true),
        'response' => Env::bool('DEBUGBAR_COLLECTORS_RESPONSE', true),
        'inertia' => Env::bool('DEBUGBAR_COLLECTORS_INERTIA', true),
        'views' => Env::bool('DEBUGBAR_COLLECTORS_VIEWS', true),
        'database' => Env::bool('DEBUGBAR_COLLECTORS_DATABASE', true),
        'logs' => Env::bool('DEBUGBAR_COLLECTORS_LOGS', true),
        'config' => Env::bool('DEBUGBAR_COLLECTORS_CONFIG', false),
    ],
    'options' => [
        'messages' => [
            'trace' => Env::bool('DEBUGBAR_OPTIONS_MESSAGES_TRACE', false),
        ],
        'config' => [
            'masked' => [
                'key',
                '*.key',
                'password',
                '*.password',
                'secret',
                '*.secret',
                'token',
                '*.token',
                'dsn',
                '*.dsn',
                '*.api_key',
                '*.private_key',
            ],
        ],
        'database' => [
            'with_bindings' => Env::bool('DEBUGBAR_OPTIONS_DATABASE_WITH_BINDINGS', false),
            'slow_threshold_ms' => Env::int('DEBUGBAR_OPTIONS_DATABASE_SLOW_THRESHOLD_MS', 100, Range::atLeast(0)),
        ],
        'response' => [
            'preview' => Env::bool('DEBUGBAR_OPTIONS_RESPONSE_PREVIEW', false),
        ],
    ],
];
```

Boolean variables accept `true`, `false`, `1`, `0`, `yes`, `no`, `on` and `off` (case-insensitive). Any other value throws a `ConfigException` at boot.

| Key | Purpose |
| --- | --- |
| `enabled` | Master switch. Defaults to `APP_DEBUG`. Ignored in production unless `allow_production` is true. |
| `allow_production` | Explicit override for the production hard-stop. Leave `false`. |
| `inject` | When true, the toolbar is injected into HTML responses before `</body>`. |
| `capture_cli` | When true, captures CLI invocations as well as HTTP requests. With the default `false`, a CLI process records nothing, so a queue worker does not accumulate queries and logs. |
| `theme` | Toolbar theme: `auto`, `light`, or `dark`. |
| `route.open` | When false, the toolbar and profiler routes are restricted to `route.allowed_ips`. Set to `true` only on trusted networks. |
| `route.allowed_ips` | Client IPs allowed to see the toolbar and reach `/_debugbar`. |
| `route.allowed_hosts` | Extra `Host` header values accepted for loopback clients, in addition to `localhost` and loopback IP literals. An entry is an exact name or a leading wildcard such as `*.test`, which matches any subdomain (`myapp.test`, `a.b.test`) but not `test` itself or `myapptest`. A malformed wildcard (`*`, `*.`, `my*.test`) throws `DebugbarConfigException`. Defaults to `['*.localhost']`; setting the key replaces the default, so keep `*.localhost` in your list if you still want it. |
| `storage.path` | Directory where request snapshots are written. A relative path resolves against the project root; an absolute path (Unix, Windows drive or UNC) is used as given. |
| `storage.max_files` | Snapshot retention cap. Older files are pruned. |
| `collectors.*` | Toggle individual collectors. The `config` collector is off by default. |
| `options.database.with_bindings` | When true, query bindings are captured, with secret-looking values masked. Defaults to `false`. |
| `options.response.preview` | When true, an HTML response body preview is stored. Defaults to `false` (env `DEBUGBAR_OPTIONS_RESPONSE_PREVIEW`). |
| `options.database.slow_threshold_ms` | Queries slower than this are highlighted. |

## Usage

The debugbar boots automatically with the framework. No controller wiring is required for the toolbar to render on HTML responses.

### Adding messages

Use the `debugbar()` helper to log a message against the current request:

```php
debugbar('Loaded dashboard');
debugbar('Payment failed', 'error', ['invoice' => $invoiceId]);
```

PSR-style level methods are also available on the instance:

```php
debugbar()?->debug('Starting import');
debugbar()?->info('Report generated');
debugbar()?->warning('Slow external API');
debugbar()?->error('Payment failed', ['invoice' => $invoiceId]);
```

### Measuring time

```php
$result = debugbar()?->measure('build report', fn () => buildReport());

debugbar()?->startMeasure('external api');
// ...
debugbar()?->stopMeasure('external api');
```

### Database, logs, and views

The package ships three plugins (`DatabaseConnectionPlugin`, `LoggerPlugin`, `ViewPlugin`) that intercept calls through Marko's `ConnectionInterface`, `LoggerInterface`, and `ViewInterface`. Anything that goes through those interfaces is captured automatically — no controller changes required.

Captured query data: type (`query` or `execute`), SQL, bindings (configurable), start offset, duration, and row count. Bindings are captured only when `options.database.with_bindings` is true; see [Sensitive value masking](#sensitive-value-masking). Queries above `options.database.slow_threshold_ms` are highlighted.

Current limitation: prepared statement execution is captured only when it goes through `ConnectionInterface::query()` or `ConnectionInterface::execute()`.

### Long-running workers

In long-running workers (RoadRunner, `queue:work`, `schedule:work` and the marko/testing HTTP `TestClient`) the debugbar is reset before each request or job: its recorded messages, measures, queries, logs and view renders are cleared and capture stops. Stored snapshots are kept. `capture_cli=true` is meant for one-shot CLI commands, not long-running workers.

### Inertia

The Inertia collector detects Marko Inertia HTML and `X-Inertia` JSON payloads from the final response body — no hard dependency on an Inertia package. It surfaces component name, URL, version, prop count, prop keys, and partial-reload headers when present. Sensitive query parameters in the stored `url` are masked.

### Profiler UI

Every captured request gets a stable debug ID. The injected toolbar starts in a compact rail showing method, duration, memory, message count, query count, log count, and URI. `Expand` opens the inline detail panel.

The toolbar links to the per-request profiler page:

```text
/_debugbar/{id}
```

The index lists stored requests:

```text
/_debugbar
```

Raw collector dataset for a request:

```text
/_debugbar/{id}/json
```

JSON/API responses are not modified, but the snapshot is still written and the per-request URL is exposed via the `X-Marko-Debugbar-Url` response header.

By default, profiler routes are available only when the debugbar is enabled and the request comes from `127.0.0.1` or `::1`. Set `DEBUGBAR_ROUTE_OPEN=true` only for trusted local/dev environments. See [Access control](#access-control) for the full rules.

### Access control

The same rules gate the injected toolbar, the debug response headers, snapshot storage, and every `/_debugbar` route. A request that fails them gets an untouched response (and a `404` from profiler routes):

1. The debugbar must be enabled and the environment must not be production (see below).
2. If `route.open` is true, every client is allowed. Otherwise:
3. A missing or invalid `REMOTE_ADDR` is denied.
4. If the request carries any proxy marker header (`X-Forwarded-For`, `Forwarded`, `X-Real-IP`, `CF-Connecting-IP`, `True-Client-IP` or `Via`), it is denied unless `REMOTE_ADDR` is listed in `routing.trusted_proxies`. Behind a trusted proxy, the visitor's address is the right-most forwarded hop that is not itself a trusted proxy; any hop that is not a valid IP denies. Only the header family chosen with `routing.trusted_proxy_headers` is parsed for the client address (`X-Forwarded-For` by default, or `Forwarded`). `X-Real-IP`, `CF-Connecting-IP`, `True-Client-IP` and `Via` are markers only, so a trusted proxy that sends only those headers is denied too. A trusted proxy that sends no usable visitor address is always denied, also when it sends only `X-Forwarded-Proto` or `X-Forwarded-Host` (or only a scheme or host in `Forwarded`). The debugbar never falls back to the proxy's own address.
5. The client IP must be in `route.allowed_ips`.
6. If the resolved client is loopback (including a forwarded loopback client behind a trusted proxy), the request `Host` header must be `localhost`, a loopback IP literal, or listed in `route.allowed_hosts`. This stops DNS rebinding, where a hostile site resolves its own name to `127.0.0.1` and reads the debugbar from the victim's browser.

Rule 4 matters when a reverse proxy (nginx, Caddy, Traefik) runs on the same host as PHP: every request then arrives from loopback, so without it any internet visitor would pass the loopback allowlist. If you develop behind such a proxy, list it in the shared proxy setting of [marko/routing](/docs/packages/routing/#behind-a-proxy), and make the proxy set or remove every `X-Forwarded-*` header:

```php title="config/routing.php"
'trusted_proxies' => ['127.0.0.1'],
```

The list accepts addresses and ranges, and a wrong entry throws `TrustedProxyException` when the app boots. With `'*'` in the list, anyone who can reach the app directly can send `X-Forwarded-For: 127.0.0.1` and `Host: localhost` and pass as a local client. Use `*` only when the proxy is the only way in.

The `Host` check (rule 6) reads `HTTP_HOST` only. The port and one trailing dot are stripped and the comparison is case-insensitive. Entries are exact names except a leading `*.` wildcard, which matches subdomains only. A missing or empty `Host` is denied. `route.open` skips it, along with the other client rules.

If you develop on a custom dev domain such as `myapp.test`, add the host or the toolbar will not appear:

```php title="config/debugbar.php"
'route' => [
    'allowed_hosts' => ['*.localhost', 'myapp.test'],  // or '*.test' for every .test host
],
```

CLI capture (`capture_cli`) has no HTTP client, so the IP rules do not apply to it.

### Production hard-stop

`Debugbar::isEnabled()` and the profiler routes return false/`404` whenever `AppEnvironment::isProduction()` is true, even if `DEBUGBAR_ENABLED` or `APP_DEBUG` is on. An unset `MARKO_ENV`/`APP_ENV` counts as production. This protects apps that ship `marko/debugbar` because `composer install` ran without `--no-dev`, or that copied a development `.env`.

To run the debugbar in a production-named environment anyway (for example a locked-down staging box), set `DEBUGBAR_ALLOW_PRODUCTION=true`. The IP rules above still apply.

### Response headers

When capturing, every response carries:

- `X-Marko-Debugbar: true`
- `X-Marko-Debugbar-Id: {id}`
- `X-Marko-Debugbar-Url: {profiler URL}`
- `Server-Timing: marko;dur={ms};desc="Marko"`

### Sensitive value masking

Request headers, `$_GET`, `$_POST`, message context and log context are masked when a key contains `authorization`, `password`, `token`, `secret`, `api-key`, `api_key` or `cookie` (case-insensitive, nested arrays included). Sensitive query-string values are also masked inside the captured request URI.

Query bindings are not captured by default. With `options.database.with_bindings` on, secret-looking string values (token-, hash- and session-id-shaped strings, and strings over 64 bytes) are shown as `[masked string(N)]`, where `N` is the byte length. Integers, emails, UUIDs, slugs and dates stay readable.

The response collector stores an HTML body preview only when `options.response.preview` is on and the body is HTML. It is off by default.

The `Cookie` request header and `Set-Cookie` response headers keep cookie names and attributes but every value is replaced with `[masked]`, so session IDs never appear in the toolbar or in stored snapshots.

Snapshots are written with mode `0600` inside a storage directory created with mode `0700`, so other local users cannot read them. A directory created by an older version keeps its existing mode; tighten it with `chmod 700 storage/debugbar` if needed. If the storage directory cannot be created or a snapshot cannot be written, `DebugbarStorage` throws a `DebugbarStorageException` that names the operating system's reason. Reading, pruning and clearing old snapshots never throw: a file that cannot be read or removed is skipped.

The config collector default mask list covers both top-level and nested keys:

- `key`, `*.key`
- `password`, `*.password`
- `secret`, `*.secret`
- `token`, `*.token`
- `dsn`, `*.dsn`
- `*.api_key`
- `*.private_key`

Top-level entries (e.g. `key`, `password`) match root config keys directly. Wildcard entries (e.g. `*.key`) match the same name at any nesting depth. Override via `debugbar.options.config.masked` in your project `config/debugbar.php` for project-specific rules.

### Upgrade note

- The toolbar and `/_debugbar` routes now disappear on custom hostnames (for example `myapp.test`) until the host is listed in `debugbar.route.allowed_hosts`.
- `options.database.with_bindings` and `options.response.preview` are now off by default. Set `DEBUGBAR_OPTIONS_DATABASE_WITH_BINDINGS=true` or `DEBUGBAR_OPTIONS_RESPONSE_PREVIEW=true` to restore them.
- Requests carrying `X-Real-IP`, `CF-Connecting-IP`, `True-Client-IP` or `Via` from a peer that is not in `routing.trusted_proxies` are now denied. For the old `debugbar.route.trusted_proxies` key, see [Trusted Proxies Have One Setting](/docs/guides/upgrading/0-17/#trusted-proxies-have-one-setting) in the upgrade guide.

## API Reference

```php
<?php

declare(strict_types=1);

namespace Marko\Debugbar;

use Closure;
use Marko\Core\Contracts\ResettableInterface;

class Debugbar implements ResettableInterface
{
    public static function current(): ?self;
    public static function forgetCurrent(): void;

    public function boot(): void;
    public function isEnabled(): bool;
    public function clientAllowed(): bool;
    public function isCapturing(): bool; // recording methods below are no-ops unless this is true and the debugbar is enabled
    public function reset(): void;
    public function id(): string;
    public function profilerUrl(): string;

    public function addMessage(
        string $message,
        string $level = 'info',
        array $context = [],
    ): void;
    public function debug(
        string $message,
        array $context = [],
    ): void;
    public function info(
        string $message,
        array $context = [],
    ): void;
    public function warning(
        string $message,
        array $context = [],
    ): void;
    public function error(
        string $message,
        array $context = [],
    ): void;

    public function startMeasure(string $name): void;
    public function stopMeasure(string $name): void;
    public function measure(
        string $name,
        Closure $callback,
    ): mixed;

    public function inject(string $html): string;
    public function collect(?string $responseBody = null): array;
}
```

The `debugbar()` helper is registered globally:

```php
function debugbar(
    ?string $message = null,
    string $level = 'info',
    array $context = [],
): ?Debugbar;
```

It returns the current `Debugbar` instance (or `null` when no request is active) and adds the message when one is provided.

## Related Packages

- [`marko/config`](/docs/packages/config/) — provides the configuration repository
- [`marko/database`](/docs/packages/database/) — `ConnectionInterface` is what the database collector intercepts
- [`marko/log`](/docs/packages/log/) — `LoggerInterface` is what the logs collector intercepts
- [`marko/view`](/docs/packages/view/) — `ViewInterface` is what the views collector intercepts
- [`marko/routing`](/docs/packages/routing/) — registers the `/_debugbar` profiler routes
