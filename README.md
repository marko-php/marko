```
██      ██   ██████   ██████    ██   ██   ██████
████  ████  ██    ██  ██   ██   ██  ██   ██    ██
██ ████ ██  ████████  ██████    █████    ██    ██
██  ██  ██  ██    ██  ██   ██   ██  ██   ██    ██
██      ██  ██    ██  ██    ██  ██   ██   ██████
```

**The modular framework, all in on PHP.**

In Marko, everything is a module: your code, the packages you install, and the framework itself. Any module can change any other, without touching its code.

[Documentation](https://marko.build/docs/) · [Get started](https://marko.build/docs/getting-started/introduction/) · [Packages](#packages)

[![PHP 8.6.0+](https://img.shields.io/badge/PHP-8.6.0%2B-7A86B8?style=flat-square)](https://www.php.net/releases/8.6/en.php)
[![License: MIT](https://img.shields.io/badge/License-MIT-E8B931?style=flat-square)](LICENSE)
[![Active Development](https://img.shields.io/badge/Status-Active%20Development-00C853?style=flat-square)](#status)
[![Latest Version](https://img.shields.io/packagist/v/marko/core?style=flat-square)](https://packagist.org/packages/marko/core)
[![Total Downloads](https://img.shields.io/packagist/dt/marko/core?style=flat-square)](https://packagist.org/packages/marko/core)

---

## Everything is a module

A module is a folder with a `composer.json`. It can hold routes, entities, templates, config, commands, or a single class. Marko finds it and wires it in.

There is no special kind of code for "the app" and another for "the framework". The router is a module. The database is a module. Your blog is a module. They all have the same structure and follow the same rules, so once you can build one, you can read, replace or extend all of them.

Modules load from three places, and later ones win:

| Location | Purpose | Priority |
|----------|---------|----------|
| `vendor/` | Framework and Composer packages | Lowest |
| `modules/` | Modules you install by hand | Middle |
| `app/` | Your application | Highest |

That order is the whole idea: **your code always has the last word.**

## Quick Start

```bash
composer create-project marko/skeleton my-app
cd my-app
vendor/bin/marko up
```

Open [http://localhost:8000](http://localhost:8000). You're looking at your first module, `app/hello`:

```php
// app/hello/src/Controller/HelloController.php
class HelloController
{
    #[Get('/')]
    public function index(): Response
    {
        return new Response('Hello from Marko!');
    }
}
```

That's the whole route. No route file, no base class, no registration.

## Change any module from your own

Now change that page without editing it. Add a second module, `app/shout`, with a `composer.json` and one class:

```php
// app/shout/src/Plugin/ShoutPlugin.php
#[Plugin(target: HelloController::class)]
class ShoutPlugin
{
    #[After]
    public function index(Response $result): Response
    {
        return new Response(strtoupper($result->body()));
    }
}
```

Reload the page: `HELLO FROM MARKO!`. Delete the module and the original is back.

Here both modules are yours. It works the same when the first one is a package you installed, or part of Marko. There are three tools, and they work on every module:

| Tool | What it does |
|---|---|
| **Plugin** | Changes the input or output of a public method |
| **Preference** | Replaces a whole class with yours, everywhere |
| **Observer** | Reacts when something happens |

## What modularity gives you

- **Upgrades stay possible.** Your changes live in your modules, so `composer update` doesn't overwrite them and there is no fork to maintain.
- **Use only what you need.** Every feature is its own package. Start with routing and add a database, queue or admin panel when you want one.
- **Drivers swap cleanly.** Database, cache, queue, mail and the rest are an interface plus a driver. Change the driver, keep your code.
- **Features stay in one place.** A module's routes, entities, templates and tests live together. Move the folder and the feature moves with it.

## All in on PHP

Marko is written for PHP 8.6, and PHP is the only language you need to extend it.

- **Configuration is PHP.** Routes, plugins and observers are attributes. Bindings and settings are plain arrays your IDE understands.
- **The API uses modern PHP.** Strict types, native enums and `Time\Duration`, not strings and bare integers.
- **Nothing is hidden.** No facades, no magic methods, no global helpers. You can follow every call.
- **Errors tell you the fix.** Marko says what went wrong, where, and what to do about it.

## Watch the Introduction

[![Introducing Marko: The Truly Modular PHP Framework](https://img.youtube.com/vi/P_1TtSBQ2vo/maxresdefault.jpg)](https://shu.st/IdMa1L)

## Packages

Marko ships as separate packages, so you install only what you need.

<details>
<summary>See all packages</summary>

### Core

| Package | Description |
|---------|-------------|
| [core](packages/core/README.md) | DI container, module discovery, bootstrap, plugin & preference systems |
| [config](packages/config/README.md) | PHP-native configuration with dot-notation access |
| [env](packages/env/README.md) | Environment variable loading |
| [routing](packages/routing/README.md) | Attribute-based HTTP routing with conflict detection |
| [roadrunner](packages/roadrunner/README.md) | RoadRunner application server driver |
| [cli](packages/cli/README.md) | Console command system with attribute-driven discovery |
| [framework](packages/framework/README.md) | Full-stack metapackage for rapid setup |

### Database

| Package | Description |
|---------|-------------|
| [database](packages/database/README.md) | Database abstraction, migrations, entity management |
| [database-pgsql](packages/database-pgsql/README.md) | PostgreSQL driver |
| [database-mysql](packages/database-mysql/README.md) | MySQL driver |
| [database-sqlite](packages/database-sqlite/README.md) | SQLite driver |
| [database-readwrite](packages/database-readwrite/README.md) | Read/write connection splitting |

### Caching

| Package | Description |
|---------|-------------|
| [cache](packages/cache/README.md) | Cache contracts and manager |
| [cache-array](packages/cache-array/README.md) | In-memory cache (testing) |
| [cache-file](packages/cache-file/README.md) | Filesystem cache driver |
| [cache-redis](packages/cache-redis/README.md) | Redis cache driver |

### Full-Page Caching

| Package | Description |
|---------|-------------|
| [page-cache](packages/page-cache/README.md) | Full-page HTTP cache contracts and middleware |
| [page-cache-file](packages/page-cache-file/README.md) | File-based page cache driver |
| [page-cache-entity](packages/page-cache-entity/README.md) | Auto-purge page cache tags on entity save/delete |

### Session

| Package | Description |
|---------|-------------|
| [session](packages/session/README.md) | Session contracts and manager |
| [session-file](packages/session-file/README.md) | File-based sessions |
| [session-database](packages/session-database/README.md) | Database-backed sessions |

### Mail

| Package | Description |
|---------|-------------|
| [mail](packages/mail/README.md) | Mail contracts and manager |
| [mail-log](packages/mail-log/README.md) | Log driver (development) |
| [mail-smtp](packages/mail-smtp/README.md) | SMTP driver |

### Queue

| Package | Description |
|---------|-------------|
| [queue](packages/queue/README.md) | Queue contracts and manager |
| [queue-sync](packages/queue-sync/README.md) | Synchronous driver (development) |
| [queue-database](packages/queue-database/README.md) | Database-backed queue |
| [queue-rabbitmq](packages/queue-rabbitmq/README.md) | RabbitMQ driver |
| [queue-redis](packages/queue-redis/README.md) | Redis driver |

### Logging

| Package | Description |
|---------|-------------|
| [log](packages/log/README.md) | PSR-3 logging contracts |
| [log-file](packages/log-file/README.md) | File-based log driver |
| [log-stream](packages/log-stream/README.md) | Stream log driver (stdout/stderr) |

### Views, Templates & Layout

| Package | Description |
|---------|-------------|
| [view](packages/view/README.md) | View contracts and template resolution |
| [view-latte](packages/view-latte/README.md) | Latte template engine integration |
| [view-twig](packages/view-twig/README.md) | Twig template engine integration |
| [layout](packages/layout/README.md) | Attribute-driven layout system with slot-based component composition |
| [forms](packages/forms/README.md) | Redirect back with flashed validation errors and old input, plus form template helpers |

### Error Handling

| Package | Description |
|---------|-------------|
| [errors](packages/errors/README.md) | Error handling contracts |
| [errors-simple](packages/errors-simple/README.md) | Minimal error handler |
| [errors-advanced](packages/errors-advanced/README.md) | Rich error pages with stack traces |

### HTTP

| Package | Description |
|---------|-------------|
| [http](packages/http/README.md) | HTTP client contracts |
| [http-guzzle](packages/http-guzzle/README.md) | Guzzle HTTP driver |

### Filesystem

| Package | Description |
|---------|-------------|
| [filesystem](packages/filesystem/README.md) | Filesystem contracts |
| [filesystem-local](packages/filesystem-local/README.md) | Local filesystem driver |
| [filesystem-s3](packages/filesystem-s3/README.md) | Amazon S3 driver |

### Encryption

| Package | Description |
|---------|-------------|
| [encryption](packages/encryption/README.md) | Encryption contracts |
| [encryption-openssl](packages/encryption-openssl/README.md) | OpenSSL driver |

### Media

| Package | Description |
|---------|-------------|
| [media](packages/media/README.md) | Image processing contracts |
| [media-gd](packages/media-gd/README.md) | GD driver |
| [media-imagick](packages/media-imagick/README.md) | ImageMagick driver |

### Pub/Sub & Real-Time

| Package | Description |
|---------|-------------|
| [broadcasting](packages/broadcasting/README.md) | Realtime broadcasting contracts and channel authorization |
| [broadcasting-amphp](packages/broadcasting-amphp/README.md) | Self-hosted async SSE broadcasting server on amphp |
| [broadcasting-mercure](packages/broadcasting-mercure/README.md) | Mercure hub broadcasting driver |
| [broadcasting-pusher](packages/broadcasting-pusher/README.md) | Pusher-protocol broadcasting driver (Pusher, Soketi, Reverb) |
| [pubsub](packages/pubsub/README.md) | Pub/Sub contracts |
| [pubsub-pgsql](packages/pubsub-pgsql/README.md) | PostgreSQL LISTEN/NOTIFY driver |
| [pubsub-redis](packages/pubsub-redis/README.md) | Redis Pub/Sub driver |
| [sse](packages/sse/README.md) | Server-Sent Events |
| [amphp](packages/amphp/README.md) | Async foundation with AMPHP |

### Security & Access Control

| Package | Description |
|---------|-------------|
| [authentication](packages/authentication/README.md) | Guard-based authentication |
| [authentication-database](packages/authentication-database/README.md) | Database-backed password reset tokens and per-device remember-me tokens |
| [authentication-passkey](packages/authentication-passkey/README.md) | Passkey (WebAuthn) sign-in and management |
| [authentication-token](packages/authentication-token/README.md) | Token/API authentication |
| [authentication-two-factor](packages/authentication-two-factor/README.md) | Two-factor authentication (TOTP + recovery codes) |
| [authorization](packages/authorization/README.md) | Policy-based authorization |
| [hashing](packages/hashing/README.md) | Password hashing |
| [security](packages/security/README.md) | Security utilities and middleware |
| [cors](packages/cors/README.md) | Cross-Origin Resource Sharing |
| [ratelimiter](packages/ratelimiter/README.md) | Request rate limiting |

### Admin

| Package | Description |
|---------|-------------|
| [admin](packages/admin/README.md) | Admin panel foundation |
| [admin-auth](packages/admin-auth/README.md) | Admin authentication |
| [admin-api](packages/admin-api/README.md) | Admin REST API |
| [admin-panel](packages/admin-panel/README.md) | Admin UI panel |
| [admin-panel-latte](packages/admin-panel-latte/README.md) | Latte templates for admin panel |
| [admin-panel-twig](packages/admin-panel-twig/README.md) | Twig templates for admin panel |

### Utilities

| Package | Description |
|---------|-------------|
| [api](packages/api/README.md) | REST API foundation |
| [clock](packages/clock/README.md) | PSR-20 system clock |
| [process](packages/process/README.md) | Run external commands and capture their output |
| [redis](packages/redis/README.md) | Shared Redis connections |
| [validation](packages/validation/README.md) | Input validation |
| [validation-database](packages/validation-database/README.md) | Entity-backed Exists and Unique rules |
| [pagination](packages/pagination/README.md) | Query result pagination |
| [notification](packages/notification/README.md) | Notification contracts |
| [notification-database](packages/notification-database/README.md) | Database notification driver |
| [translation](packages/translation/README.md) | Translation contracts |
| [translation-file](packages/translation-file/README.md) | File-based translations |
| [search](packages/search/README.md) | Search abstraction |
| [scheduler](packages/scheduler/README.md) | Task scheduling |
| [health](packages/health/README.md) | Health check endpoints |
| [webhook](packages/webhook/README.md) | Webhook handling |
| [devserver](packages/devserver/README.md) | Local development server |
| [debugbar](packages/debugbar/README.md) | Development debugbar and request profiler |

### Frontend & Build

| Package | Description |
|---------|-------------|
| [vite](packages/vite/README.md) | Vite integration — asset manifest resolution, dev-server detection and template functions |
| [inertia](packages/inertia/README.md) | Inertia.js protocol — middleware, response factory, shared data, SSR |
| [inertia-react](packages/inertia-react/README.md) | React frontend marker binding for Inertia |
| [inertia-svelte](packages/inertia-svelte/README.md) | Svelte frontend marker binding for Inertia |
| [inertia-vue](packages/inertia-vue/README.md) | Vue 3 frontend marker binding for Inertia |

### Documentation

| Package | Description |
|---------|-------------|
| [docs](packages/docs/README.md) | Documentation search contracts |
| [docs-markdown](packages/docs-markdown/README.md) | Canonical Marko documentation content |
| [docs-fts](packages/docs-fts/README.md) | FTS5 lexical search driver for documentation |

### AI-Assisted Development

| Package | Description |
|---------|-------------|
| [devai](packages/devai/README.md) | AI tooling installer/orchestrator — wires MCP, LSP, and per-agent configs |
| [mcp](packages/mcp/README.md) | Model Context Protocol server exposing Marko codebase introspection |
| [lsp](packages/lsp/README.md) | Language Server Protocol implementation for Marko semantics |
| [codeindexer](packages/codeindexer/README.md) | Shared static-analysis library backing the AI tooling |
| [claude-plugins](packages/claude-plugins/README.md) | Claude Code marketplace manifest and plugin assets |

### Testing

| Package | Description |
|---------|-------------|
| [testing](packages/testing/README.md) | Test fakes, assertions, and Pest expectations |

</details>

## Requirements

- PHP 8.6.0+
- Composer 2.x

## Status

Marko is in **active development**. The architecture is stable, but APIs may evolve before the 1.0 release. We welcome early adopters and feedback.

## Contributing

Marko is developed as a monorepo. All packages live under `packages/` and are tested together.

```bash
# Clone the repository
git clone https://github.com/marko-php/marko.git
cd marko

# Install dependencies
composer install

# Run tests
composer test

# Check code style
./vendor/bin/phpcs
```

## Credits

Created by [Mark Shust](https://markshust.com)

## License

Marko is open-source software licensed under the [MIT License](LICENSE).
