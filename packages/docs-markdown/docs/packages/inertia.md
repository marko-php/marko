---
title: marko/inertia
description: Inertia.js protocol integration for the Marko Framework - middleware, response factory, shared data, partial reloads, and optional SSR support.
---

Inertia.js protocol integration for the Marko Framework. It renders Inertia page objects as JSON for Inertia requests, emits the initial HTML shell for browser visits, integrates with `marko/vite` for frontend assets, and provides shared props, lazy props, partial reloads, flash messages, asset version checks, and optional SSR.

## Installation

```bash
composer require marko/inertia
```

`marko/inertia` depends on `marko/vite`, `marko/session`, `marko/routing`, `marko/validation`, and `marko/config`. `marko/session` has no driver of its own, so also install one, such as [`marko/session-file`](/docs/packages/session-file/):

```bash
composer require marko/session-file
```

## Configuration

Configure via `config/inertia.php`:

```php title="config/inertia.php"
<?php

declare(strict_types=1);

use Marko\Config\Env;

return [
    'version' => null,
    'asset_entry' => null,
    'ssr' => [
        'enabled' => Env::bool('INERTIA_SSR_ENABLED', false),
        'url' => Env::string('INERTIA_SSR_URL', 'http://localhost:13714'),
    ],
];
```

| Key | Purpose |
| --- | --- |
| `version` | Asset version included in every Inertia page object. Set to `null` to disable version mismatch handling. |
| `asset_entry` | Default Vite entry used by `render()` when no `$assetEntry` argument is passed. Frontend companion packages (`marko/inertia-react`, `marko/inertia-vue`, `marko/inertia-svelte`) overlay this slot via `config/inertia.php` so installing one swaps the entry without code changes. |
| `ssr.enabled` | When true, the initial browser response attempts to render through the configured Inertia SSR server. |
| `ssr.url` | Base URL of the SSR server, without a query string. Used by the SSR client when SSR is enabled. |

## Usage

Inject `Inertia` into a controller and return `render()` from route actions:

```php title="app/web/src/Controller/DashboardController.php"
<?php

declare(strict_types=1);

namespace App\Web\Controller;

use Marko\Inertia\Inertia;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;

class DashboardController
{
    public function __construct(
        private readonly Inertia $inertia,
    ) {}

    public function index(Request $request): Response
    {
        return $this->inertia->render($request, 'Dashboard', [
            'user' => ['name' => 'Paulo'],
            'stats' => fn (): array => ['orders' => 12],
        ]);
    }
}
```

For an Inertia request (`X-Inertia: true`), `render()` returns JSON:

```json
{
    "component": "Dashboard",
    "props": {
        "errors": {},
        "flash": [],
        "user": {
            "name": "Paulo"
        },
        "stats": {
            "orders": 12
        }
    },
    "url": "/dashboard",
    "version": null
}
```

For a normal browser visit, `render()` returns the initial HTML shell with the page JSON embedded and Vite head tags included.

Dates in props reach the browser and the SSR server as RFC 3339 strings, see [Dates in JSON](/docs/packages/routing/#dates-in-json). A value that cannot be written as JSON throws, see [Lazy Props and Partial Reloads](#lazy-props-and-partial-reloads).

### Asset Entries

The Vite entry resolves in this order:

1. The `$assetEntry` argument passed to `render()` (highest priority).
2. The `inertia.asset_entry` config slot, typically populated by a frontend companion package (`marko/inertia-react`, `marko/inertia-vue`, `marko/inertia-svelte`).
3. The `vite.entry` fallback from `marko/vite`.

Pass an asset entry per call to override the configured default:

```php
return $this->inertia->render(
    request: $request,
    component: 'Dashboard',
    props: ['user' => ['name' => 'Paulo']],
    assetEntry: 'app/react-web/resources/js/app.jsx',
);
```

### Shared Props

Use `share()` to attach props to every response:

```php
$this->inertia->share('auth', [
    'user' => [
        'name' => 'Paulo',
    ],
]);

$this->inertia->share([
    'appName' => 'Marko',
    'locale' => 'en',
]);
```

Shared props are merged after the built-in `errors` and `flash` props, then page props are merged last.

### Long-Running Processes

`Inertia` implements `Marko\Core\Contracts\ResettableInterface`. In a long-running worker (e.g. Swoole, RoadRunner), call `reset()` between requests to clear `$shared` so props shared by one request's middleware are never present in a later request's Inertia response:

```php
use Marko\Core\Contracts\ResettableInterface;

if ($this->inertia instanceof ResettableInterface) {
    $this->inertia->reset();
}
```

See [`marko/roadrunner`'s reset lifecycle section](/docs/packages/roadrunner/#reset-lifecycle-and-the-stateful-singleton-rule) for how this runs automatically before each request under that driver.

### Lazy Props and Partial Reloads

Props may be closures. They are evaluated for full loads and for partial reloads that include the prop:

```php
return $this->inertia->render($request, 'Reports/Index', [
    'filters' => $filters,
    'results' => fn (): array => $this->reportService->search($filters),
]);
```

Only a prop itself may be a closure, and that includes a shared prop. It is resolved before the page is encoded. A closure nested inside a prop cannot be written as JSON, so `render()` throws `UnencodableValueException` (a `JsonException`) naming the path, such as `props.user.posts`. Make the whole prop a closure instead:

```php
return $this->inertia->render($request, 'Users/Show', [
    'user' => fn (): array => [
        'name' => $user->name,
        'posts' => $this->postService->recentFor($user),
    ],
]);
```

The package supports `X-Inertia-Partial-Component`, `X-Inertia-Partial-Data`, and `X-Inertia-Partial-Except`. The `errors` and `flash` props remain available during partial reloads.

### Flash Messages

Flash messages are stored in the active session and exposed through the `flash` prop:

```php
$this->inertia->flash('success', 'Settings saved.');
```

Multiple messages may be flashed under the same key:

```php
$this->inertia->flash('notice', [
    'Profile updated.',
    'Notification settings saved.',
]);
```

### Validation Errors

The `errors` prop carries the validation errors a failed form submission flashed, read through [`FlashedFormStateInterface`](/docs/packages/validation/#flashedformstateinterface). Install [marko/forms](/docs/packages/forms/): a failed submission is redirected back with `303`, and the page it lands on gets the errors:

```json
{
    "errors": {
        "email": ["The email field is required."]
    }
}
```

Each field maps to its list of messages, so the first one is `errors.email[0]` on the client. Without marko/forms, or when nothing was flashed, `errors` is an empty object (`{}`).

### Redirects

Use `location()` for external or non-Inertia redirects:

```php
return $this->inertia->location('https://example.com');
```

This returns a `409` response with the `X-Inertia-Location` header.

### Middleware

Add `InertiaMiddleware` to controllers that return Inertia responses:

```php title="app/web/src/Controller/DashboardController.php"
<?php

declare(strict_types=1);

namespace App\Web\Controller;

use Marko\Inertia\Inertia;
use Marko\Inertia\Middleware\InertiaMiddleware;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Middleware;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;

#[Middleware(InertiaMiddleware::class)]
class DashboardController
{
    public function __construct(
        private readonly Inertia $inertia,
    ) {}

    #[Get('/dashboard')]
    public function index(Request $request): Response
    {
        return $this->inertia->render($request, 'Dashboard');
    }
}
```

The middleware adds `Vary: X-Inertia`, converts Inertia redirects from `302` to `303` on `PUT`, `PATCH` and `DELETE` requests, and returns `409` with `X-Inertia-Location` when a GET request sends a stale `X-Inertia-Version`.

### Server-Side Rendering

When `inertia.ssr.enabled` is true, the HTML shell posts the page object to `/render` on `inertia.ssr.url`. If the URL already ends in `/render`, it is used as it is. A successful SSR response must return JSON with a non-empty `body` string and an optional `head`. Inertia's server sends `head` as a list of strings:

```json
{
    "head": ["<title>Dashboard</title>", "<meta name=\"description\" content=\"Your dashboard\">"],
    "body": "<div id=\"app\">...</div>"
}
```

A plain string for `head` is accepted too.

When the rendered head has a `<title>`, the HTML shell leaves out its default `<title>`.

A custom SSR server must serve `/render`. Otherwise, bind your own `SsrTransportInterface`, which receives the full URL with `/render` already added.

If the SSR server is down or times out, Marko falls back to the client-rendered HTML shell.

An answer Marko cannot use is handled by environment. This covers `NOT_FOUND`, invalid JSON, an `error` key, no `body`, and the status 500 that Inertia sends when a render fails. In development, Marko throws `SsrException`. In every other environment, Marko logs the problem and falls back to the client-rendered HTML shell. The message goes to the application's log when `marko/log` is installed, and to PHP's error log otherwise.

Configuration errors still throw loud Marko exceptions.

## Errors

Following Marko's loud-errors principle, missing or invalid Inertia configuration throws rather than silently degrading.

`Marko\Inertia\Exceptions\InertiaConfigurationException` is thrown when:

- `inertia.version` is missing, or is not a string, number, or `null`.
- `inertia.ssr.enabled` is missing or invalid.
- `inertia.ssr.url` is missing, invalid, or empty when SSR rendering is attempted.

`Marko\Inertia\Exceptions\SsrException` is thrown in development when the SSR server answers with something Marko cannot use. In every other environment the problem is logged and the page falls back to client rendering.

The transport returns `null` only when there was no HTTP answer (server down, timeout, or no curl). Any other answer reaches `SsrClient`.

## API Reference

```php
<?php

declare(strict_types=1);

namespace Marko\Inertia;

use Marko\Core\Contracts\ResettableInterface;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;

class Inertia implements ResettableInterface
{
    public function share(
        array|string $key,
        mixed $value = null,
    ): void;
    public function reset(): void;
    public function flash(
        string $key,
        string|array $value,
    ): void;
    public function render(
        Request $request,
        string $component,
        array $props = [],
        ?string $assetEntry = null,
    ): Response;
    public function location(string $url): Response;
    public function isInertiaRequest(Request $request): bool;
    public function version(): ?string;
}
```

```php
<?php

declare(strict_types=1);

namespace Marko\Inertia\Ssr;

interface SsrTransportInterface
{
    public function post(
        string $url,
        string $body,
    ): ?string;
}
```

## Related Packages

- [`marko/vite`](/docs/packages/vite/) - renders frontend asset tags for the Inertia HTML shell
- [`marko/session`](/docs/packages/session/) - stores flash messages
- [`marko/forms`](/docs/packages/forms/) - flashes validation errors on redirect back, which fill the `errors` prop
- [`marko/validation`](/docs/packages/validation/) - defines `FlashedFormStateInterface`, the reader behind the `errors` prop
- [`marko/routing`](/docs/packages/routing/) - provides requests, responses, and middleware
- [`marko/config`](/docs/packages/config/) - provides the configuration repository
- [`marko/env`](/docs/packages/env/) - loads a `.env` file into the environment that `config/inertia.php` reads with [`Env`](/docs/packages/config/#environment-variables). Installed by the [skeleton](/docs/packages/skeleton/), not by this package
