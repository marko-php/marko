```
██      ██   ██████   ██████    ██   ██   ██████
████  ████  ██    ██  ██   ██   ██  ██   ██    ██
██ ████ ██  ████████  ██████    █████    ██    ██
██  ██  ██  ██    ██  ██   ██   ██  ██   ██    ██
██      ██  ██    ██  ██    ██  ██   ██   ██████
```

**The Modular PHP Framework.**

In Marko, everything is a module: your code, the modules you buy or install, and the framework itself. Any module can change any other, without touching its code.

[Documentation](https://marko.build/docs/) · [Watch the intro](https://shu.st/IdMa1L) · [Get started](https://marko.build/docs/getting-started/introduction/) · [Why Marko?](#why-marko) · [Packages](#packages)

[![PHP 8.6.0+](https://img.shields.io/badge/PHP-8.6.0%2B-7A86B8?style=flat-square)](https://www.php.net/releases/8.6/en.php)
[![License: MIT](https://img.shields.io/badge/License-MIT-E8B931?style=flat-square)](LICENSE)
[![Active Development](https://img.shields.io/badge/Status-Active%20Development-00C853?style=flat-square)](#status)
[![Latest Version](https://img.shields.io/packagist/v/marko/core?style=flat-square)](https://packagist.org/packages/marko/core)
[![Total Downloads](https://img.shields.io/packagist/dt/marko/core?style=flat-square)](https://packagist.org/packages/marko/core)

---

## Why Marko?

Some applications are never finished by one team. A store adds a payment module, a shipping module, and a theme from three different vendors, then a developer has to make them behave as one. That is the world of Magento, Drupal, and WordPress: platforms built on modules that other people wrote.

Marko is a framework for building applications like that, without the platform's weight.

### "Can't I do that with Symfony components?"

Components and modules solve different problems.

A **component** is a library. Your code calls it. Symfony's are excellent, but a pile of components doesn't say how one finished feature changes another.

A **module** is a finished feature: its routes, entities, templates, config, and commands in one folder. And in Marko, every module can be changed from the outside by any other.

Say you buy a checkout module, and your client needs one step to work differently:

| | What you do |
|---|---|
| **Most frameworks** | Look for a hook, an event, a setting, or a service you can swap. If the author didn't leave one in the right place, fork the package and maintain it yourself |
| **Marko** | Write a small module that changes that one method. The checkout module stays as it is, and you can still update it |

The author doesn't have to plan for it, and there is no list of approved extension points. It works on every module, and **the framework is made of modules too**, so it works on the router, the cache, and the mailer in exactly the same way.

That's what modular means here: not just "split into packages", but "every part of a module can be replaced or changed by a part in another module".

[![Introducing Marko: The Truly Modular PHP Framework](https://img.youtube.com/vi/P_1TtSBQ2vo/maxresdefault.jpg)](https://shu.st/IdMa1L)

*Prefer to watch? [Introducing Marko](https://shu.st/IdMa1L) explains what it is and how it works.*

## Everything is a module

A module is a folder with a `composer.json`. Marko finds it and wires it in. Modules load from three places, and later ones win:

| Location | What goes there | Priority |
|----------|-----------------|----------|
| `vendor/` | The framework, and packages you install with Composer | Lowest |
| `modules/` | Modules you bought or downloaded. Drop the folder in | Middle |
| `app/` | Your own modules | Highest |

That order is the whole idea: **your code always has the last word.**

## Quick Start

```bash
composer create-project marko/skeleton my-app
cd my-app
cp .env.example .env
```

Start the dev server:

```bash
composer global require marko/cli
marko up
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

Now change that page without editing it. Add a second module, `app/shout`, with two files. First `composer.json`:

```json
{
    "name": "app/shout",
    "autoload": {
        "psr-4": {
            "App\\Shout\\": "src/"
        }
    },
    "extra": {
        "marko": {
            "module": true
        }
    }
}
```

Then `src/Plugin/ShoutPlugin.php`:

```php
<?php

declare(strict_types=1);

namespace App\Shout\Plugin;

use App\Hello\Controller\HelloController;
use Marko\Core\Attributes\After;
use Marko\Core\Attributes\Plugin;
use Marko\Routing\Http\Response;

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

Reload the page: `HELLO FROM MARKO!`. Delete the folder and the original is back.

Here both modules are yours. It works the same when the first one is a module you bought, or part of Marko. You have three tools:

| Tool | What it does |
|---|---|
| **Plugin** | Changes the input or output of a public method |
| **Preference** | Replaces a whole class with yours, everywhere |
| **Observer** | Reacts when something happens |

Next: [build your first application](https://marko.build/docs/getting-started/first-application/).

## What you get

### Upgrades don't overwrite your work

Your changes live in your own modules. Update a package and they are still there. No patched vendor files, no fork to maintain.

### Only what you need

Every feature is its own package. A new app starts with a small core and nothing it doesn't use. Add a database, a queue, or an admin panel when you want one. Less code means less to load, less to upgrade, and less to understand.

### It's just PHP

No XML, no YAML, and no domain-specific language to wire it all together. Routes, plugins, and observers are PHP attributes. Settings are PHP arrays. If you know PHP, you can read all of Marko.

### No magic

No facades, no magic methods, no hidden conventions. Dependencies are in the constructor and every class can be opened and read. And when a plugin does change a class, you can see it: Marko's editor support shows the plugins and observers of a class right above it. You never have to guess what happens or where.

### Errors that tell you the fix

Marko doesn't stop at what went wrong. Misspell a method in the plugin above and you get this (shortened here):

```
Error: Plugin 'App\Shout\Plugin\ShoutPlugin' hooks 'HelloController::indx()',
       but 'HelloController' has no method indx()
  Context: While registering plugin 'App\Shout\Plugin\ShoutPlugin'
           targeting 'HelloController'
  Suggestion: The closest method of 'HelloController' that can be hooked is index()
```

Marko's rule is that nothing fails silently. If it can't do what your code says, it stops and tells you why.

### Made for AI agents

Marko comes with its own tools for AI-assisted development, so an agent works from your real project instead of guessing:

```bash
composer require --dev marko/devai
marko devai:install
```

- An **MCP server** lets the agent look up your modules, routes, config, plugins, and observers.
- A **language server** gives your editor completions, definitions, and errors for Marko code.
- **Guidelines and skills** teach it how Marko does things, and any package can bring its own.

It sets up Claude Code, Codex, Cursor, GitHub Copilot, Gemini CLI, and JetBrains Junie. Explicit code and clear errors help agents as much as they help you. [Read more](https://marko.build/docs/ai-assisted-development/).

## Where you might be coming from

| If you know | You'll recognize | What's different |
|---|---|---|
| **Magento** | Modules, plugins, preferences, and observers | No XML, no generated code to manage, and a small core instead of a whole platform |
| **Drupal** | A site assembled from modules | Plain PHP instead of YAML files, and no hook names to learn |
| **WordPress** | A large ecosystem of plugins you can drop in | Change any class, not only the places that offer a hook |
| **Laravel** | Clean APIs and a fast start | Dependencies you can see instead of facades, and packages you can change from the outside |

In one line: **Magento's extensibility, with Laravel's developer experience.** There are guides for [Magento](https://marko.build/docs/guides/coming-from-magento/) and [Laravel](https://marko.build/docs/guides/coming-from-laravel/) developers.

## Packages

Marko ships as separate packages, so you install only what you need.

<details>
<summary><strong>See all packages</strong></summary>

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
| [log](packages/log/README.md) | Logging contracts, shared logger, and formatters |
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
| [vite](packages/vite/README.md) | Vite integration — asset manifest resolution, dev-server detection, and template functions |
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
