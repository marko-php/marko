---
title: Modularity
description: How Marko's module system works — discovery, priority, and composition.
---

Marko's **module system** is the foundation of the framework. Every feature — routing, caching, authentication, your business logic — is a module. Understanding how the module system works — how modules are discovered, prioritized, and composed — unlocks the full power of Marko.

## What Is a Module?

The module system treats a module as any Composer package that Marko recognizes. At minimum, it needs a `name`, PSR-4 `autoload` mapping, and the `extra.marko.module` flag set to `true`:

```json title="composer.json"
{
    "name": "app/blog",
    "autoload": {
        "psr-4": {
            "App\\Blog\\": "src/"
        }
    },
    "extra": {
        "marko": {
            "module": true
        }
    }
}
```

The `extra.marko.module` flag tells Marko this package should be wired into the application. Without it, a package in `vendor/` is treated as a plain Composer dependency — installed but not discovered by the module system. In `app/`, a folder with a `src/` directory or a `module.php` and no flag throws an error instead, so a forgotten flag is never silent. Set the flag to `false` to say the folder is not a module.

No service provider registration, no boot methods, no kernel configuration. Marko discovers modules automatically.

## Module Discovery

Marko scans three locations for modules, in priority order:

```
app/        → Your application (wins all conflicts)
modules/    → Third-party (overrides vendor)
vendor/     → Composer packages (base defaults)
```

Discovery is automatic. Drop a module in `app/` or `modules/`, and Marko picks it up on the next request.

Module names are unique. Two enabled modules with the same composer name stop the boot with a `ModuleException` that names both folders. The priority above decides between bindings, templates, and other values. It never replaces a whole module, so to change a `vendor/` module, override the parts you need from a module with its own name. A disabled namesake is no conflict, and one folder found twice, such as a symlinked path repository, is one module.

In development, no rebuild step is needed for the **application** to see a new module --- discovery runs live on every request. In production, run `marko discovery:cache` on each deploy if you use the [discovery cache](/docs/packages/core/#discovery-cache). The [code index](/docs/packages/codeindexer/) used by AI tooling (the [MCP](/docs/packages/mcp/) or [LSP](/docs/packages/lsp/) server) is equally hands-free for `app/` and `modules/`: the running server re-checks staleness on every read, so a freshly created module appears in tooling on the very next tool call with no `indexer:rebuild` required. The only case still needing an explicit `marko indexer:rebuild` is a vendor change — a new or removed package installed via `composer require` or `composer update`.

## The `module.php` File

Each module can optionally include a `module.php` at its root. This file declares the module's dependency injection wiring:

```php title="module.php"
<?php

declare(strict_types=1);

use App\Blog\Repository\PostRepository;
use App\Blog\Repository\PostRepositoryInterface;

return [
    // Bind interfaces to implementations
    'bindings' => [
        PostRepositoryInterface::class => PostRepository::class,
    ],

    // Register shared instances (created once, reused)
    'singletons' => [
        PostRepositoryInterface::class,
    ],
];
```

### What Can `module.php` Declare?

| Key | Purpose |
|---|---|
| `bindings` | Map interfaces to concrete implementations |
| `fallbacks` | Map interfaces to backup implementations that any `bindings` entry replaces (see [Fallbacks](/docs/concepts/dependency-injection/#fallbacks)) |
| `arguments` | Set individual constructor arguments by parameter name; the rest autowire (see [Argument Substitution](/docs/concepts/dependency-injection/#argument-substitution)) |
| `singletons` | Interfaces or classes that should only be instantiated once |
| `enabled` | Set to `false` to turn the module off (default `true`) |
| `sequence` | Load `after` or `before` other modules when there is no `composer.json` `require` between them |
| `boot` | Closure run once every module's bindings are registered, with its parameters injected |
| `shutdown` | Closure run when the application shuts down, with its parameters injected |
| `globalMiddleware` | Middleware classes that run on every route |
| `discovery` | Classes that add their own section to the discovery cache |
| `plugins` | Order lists for plugins, and switches for one method (see [Plugin Order](/docs/concepts/plugins/#plugin-order)) |
| `disabledPlugins` | Plugins to turn off on every method they act on (see [Turning Plugins Off and On](/docs/concepts/plugins/#turning-plugins-off-and-on)) |
| `enabledPlugins` | Plugins to turn back on after another module turned them off |

These are the only valid keys. An unknown key, such as `preferences`, throws an error that lists the valid keys and, for a typo, suggests the closest one.

## Interface/Implementation Split

Marko packages follow a deliberate pattern: interfaces and implementations are separate packages.

```
marko/cache          → CacheInterface (the contract)
marko/cache-file     → FileCacheDriver (file-based)
marko/cache-redis    → RedisCacheDriver (Redis-based)
```

Your application code depends on the **interface package**:

```php title="app/catalog/src/Service/ProductService.php"
<?php

declare(strict_types=1);

namespace App\Catalog\Service;

use Marko\Cache\Contracts\CacheInterface;

readonly class ProductService
{
    public function __construct(
        private CacheInterface $cache,
    ) {}
}
```

The **implementation** is wired in `module.php`. To switch from file cache to Redis, change one binding — zero application code changes.

### Unsupported Features

A driver sometimes cannot do something its interface declares (the SQLite driver has no containment operator for object needles in `whereJsonContains()`). Marko handles this one way:

- The method stays on the interface when most drivers can do it.
- The driver **throws** an exception implementing `Marko\Core\Exceptions\UnsupportedFeatureExceptionInterface`. It exposes `getFeature()`, `getDriver()`, `getContext()` and `getSuggestion()`. Packages whose callers catch their own exception type ship a subclass (for example `UnsupportedMigrationFeatureException`), so existing `catch` blocks keep working.
- A driver may return a no-op only when the method's promise still holds, and documents it. The sync queue is the one named carve-out: it runs delayed jobs immediately because it exists to execute inline in development.
- A separate capability check, like `ConnectionInterface::supportsReturning()`, exists only when callers must choose a path before calling.

Catch the interface to handle any driver's gap:

```php
use Marko\Core\Exceptions\UnsupportedFeatureExceptionInterface;
use Time\Duration;

try {
    $queue->later(Duration::fromSeconds(60), $job);
} catch (UnsupportedFeatureExceptionInterface $exception) {
    $logger->warning($exception->getFeature() . ' unavailable on ' . $exception->getDriver());
}
```

## Module Composition

Modules can build on each other. An `acme/blog` module might depend on `marko/routing`, `marko/database`, and `marko/view` — but you never wire that manually. Composer handles the dependency graph, and Marko handles the module discovery.

```json title="composer.json"
{
    "name": "acme/blog",
    "require": {
        "marko/core": "*",
        "marko/routing": "*",
        "marko/database": "*",
        "marko/view": "*"
    },
    "autoload": {
        "psr-4": {
            "Acme\\Blog\\": "src/"
        }
    },
    "extra": {
        "marko": {
            "module": true
        }
    }
}
```

## Overriding Vendor Behavior

The priority system means your `app/` modules always win. But Marko provides structured ways to customize vendor behavior:

- **[Preferences](/docs/concepts/preferences/)** — Replace a concrete class entirely
- **[Plugins](/docs/concepts/plugins/)** — Modify a method's input or output without replacing the class
- **[Events & Observers](/docs/concepts/events/)** — React to things happening in the system

## Next Steps

- [Dependency Injection](/docs/concepts/dependency-injection/) — how the container resolves modules
- [Preferences](/docs/concepts/preferences/) — swapping implementations
- [Plugins](/docs/concepts/plugins/) — intercepting method calls
- [Core Package](/docs/packages/core/) — API reference for module discovery and the DI container
- [Routing Guide](/docs/guides/routing/) — define and handle HTTP routes
