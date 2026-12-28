# Marko Framework: Master Architecture Document

> **Opinionated, not restrictive. There's always a way - it's just the right way.**

---

## Table of Contents

1. [Philosophy](#philosophy)
2. [Core Equation](#core-equation)
3. [Before Writing Code](#before-writing-code)
4. [Package Inventory](#package-inventory)
5. [Naming Conventions](#naming-conventions)
6. [Directory Structure](#directory-structure)
7. [Module System](#module-system)
8. [Package Architecture](#package-architecture)
9. [Dependency Injection](#dependency-injection)
10. [Plugin System](#plugin-system)
11. [Event System](#event-system)
12. [Routing](#routing)
13. [Configuration](#configuration)
14. [PHP Attributes](#php-attributes)
15. [CLI System](#cli-system)
16. [Error Handling](#error-handling)
17. [Bootstrap Process](#bootstrap-process)
18. [Development & Release Process](#development--release-process)

---

## Philosophy

### Core Belief

Developers need protection from themselves, but not limitation. Every bad pattern has a good alternative. Marko doesn't block functionality - it redirects it toward better architecture.

### Learning from Others

Marko draws inspiration from the PHP frameworks that came before it.

**From Magento**, Marko takes the powerful concepts of true modularity, dependency injection with preferences and plugins, event-driven architecture, and service contracts. These architectural patterns enable the kind of extensibility that powers large-scale applications.

**From Laravel**, Marko takes the focus on developer experience - clean syntax, readable code, excellent tooling, and the principle that a framework should be enjoyable to use.

**What Marko adds** is the combination of both, with strong opinions that protect developers from common pitfalls: no XML configuration, no magic methods, explicit everything, and loud errors that guide rather than confuse.

### Opinionated, Not Restrictive

Marko makes the right thing easy and the wrong thing annoying. Not impossible. Annoying.

You can always accomplish what you need. You just can't accomplish it the lazy way that creates technical debt.

Every "no" comes with a "yes, this way instead”. The framework teaches. The guardrails guide, they don't wall.

### One Way to Do Something

Every job in Marko has one way to do it, and the docs show that way. Two forms that do the same job cost more than they give: every reader has to learn both, every tool has to support both, and each case where they differ needs its own rule.

Before adding a second form of anything (a second syntax, a second return shape, an option that does what an existing one does), apply this test:

- **Does it solve a problem the existing way cannot?** Convenience and taste are not problems. If the existing way works, the answer is no.
- **Can the existing way be improved instead?** Then change it, in a breaking release if needed, and keep one way.
- **Is it for a project that needs something else?** That is what Preferences and plugins are for. They are the sharp knives. The framework's own API still has one form.

A second form that is added anyway replaces the first: the old one is deprecated and removed at the next breaking release. Two forms never stay side by side for good.

Examples of the rule in use: attributes are the only way to attach metadata to code, with no XML or config alternative. A before plugin changes arguments by returning the full list in order, with no keyed form. Arguments are passed by position, with names only in attributes, after a skipped optional parameter, and on Marko exception calls with two or more arguments (code standards rule 18, enforced by Rector).

### Target Developer

Marko is for:

- Developers who value architectural consistency
- Team leads who desire predictable codebases
- Agencies busy maintaining multiple client projects
- Senior devs who want to enforce best practices & patterns
- Anyone who wishes to build a modular application that lasts

### Loud Errors

Marko fails loudly. No silent failures. No ambiguous behavior. Every decision is explicit. Every conflict is surfaced. Every mistake is caught early with helpful messages that explain what went wrong and how to fix it.

---

## Core Equation

```
Marko = Enterprise-grade extensibility
  + Modern developer experience
  + Strong opinions
```

### Extensibility Features

- True modularity where everything is a module
- Dependency injection with preferences and plugins
- Events and observers
- Service contracts via interfaces
- Module fallback chains

### Developer Experience Features

- Clean, expressive syntax
- PHP-native configuration (no XML or DSL)
- Simple, powerful CLI
- Readable, self-documenting code
- IDE-friendly with full type support

### Strong Opinions

- One way to do things, documented clearly
- Explicit over implicit
- Loud errors over silent failures
- Constraints that create quality

---

## Before Writing Code

### Discovery First

Before implementing new functionality, always check what already exists. Marko follows an interface/driver architecture - many features you need are already implemented.

### Checklist

**Before writing code:**

1. **Check for existing packages** - Scan `packages/` for functionality that might already exist
2. **Use interface packages, not driver packages** - Depend on `marko/log`, not `marko/log-file`. Let the application choose the driver.
3. **Check the Package Inventory** - Review the inventory below before creating new packages
4. **Follow the interface/driver split** - If building new infrastructure, create the interface package first, then driver packages

**After creating a new package:**

5. **Update the Package Inventory** - Add the new package to the inventory section in this document so it stays current

### Common Mistakes to Avoid

| Mistake | Correct Approach |
|---------|------------------|
| Writing custom file logging | Use existing `LoggerInterface` from `marko/log` |
| Direct database queries | Use `ConnectionInterface` from `marko/database` |
| Custom caching logic | Use `CacheInterface` from `marko/cache` |
| Rolling your own config parsing | Use `ConfigRepositoryInterface` from `marko/config` |
| Depending on a driver package | Depend on the interface package instead |

### Why Interface Packages

When your code depends on `marko/log` (interface) instead of `marko/log-file` (driver):

- **Flexibility**: Applications can swap drivers without changing your code
- **Testing**: Tests can use lightweight drivers (array, null) instead of file I/O
- **Decoupling**: Your package doesn't dictate implementation details
- **Composability**: Multiple packages can share the same logger instance

---

## Package Inventory

### Core Infrastructure

| Package | Type | Description |
|---------|------|-------------|
| `marko/core` | Core | Bootstrap, DI container, module loader |
| `marko/config` | Core | Configuration repository and access |
| `marko/env` | Core | Environment variable loading |
| `marko/routing` | Core | Route attributes and router |
| `marko/cli` | Core | Global CLI command (thin client) |

### Logging

| Package | Type | Description |
|---------|------|-------------|
| `marko/log` | Interface | `LoggerInterface`, formatters, log levels |
| `marko/log-file` | Driver | File-based logging with rotation |
| `marko/log-stream` | Driver | stdout/stderr logging for containers |

### Database

| Package | Type | Description |
|---------|------|-------------|
| `marko/database` | Interface | `ConnectionInterface`, query builder interfaces |
| `marko/database-mysql` | Driver | MySQL/MariaDB implementation |
| `marko/database-pgsql` | Driver | PostgreSQL implementation |
| `marko/database-sqlite` | Driver | SQLite implementation (file or in-memory; table-rebuild ALTERs) |
| `marko/database-readwrite` | Driver | Read/write split decorator; routes reads to replicas, writes to primary |

### Caching

| Package | Type | Description |
|---------|------|-------------|
| `marko/cache` | Interface | `CacheInterface`, cache items |
| `marko/cache-file` | Driver | File-based caching |
| `marko/cache-array` | Driver | In-memory caching; one cache per application, for as long as the PHP process runs |
| `marko/cache-redis` | Driver | Redis caching with signed values and atomic locks that hold across hosts |

### Mail

| Package | Type | Description |
|---------|------|-------------|
| `marko/mail` | Interface | `MailerInterface`, `Message` builder |
| `marko/mail-smtp` | Driver | SMTP transport |
| `marko/mail-log` | Driver | Logs emails via LoggerInterface (dev/testing) |

### Queue

| Package | Type | Description |
|---------|------|-------------|
| `marko/queue` | Interface | `QueueInterface`, job dispatching |
| `marko/queue-sync` | Driver | Synchronous (immediate) execution |
| `marko/queue-database` | Driver | Database-backed queue |
| `marko/queue-redis` | Driver | Redis-backed queue |
| `marko/queue-rabbitmq` | Driver | RabbitMQ (AMQP) queue |

### View/Templates

| Package | Type | Description |
|---------|------|-------------|
| `marko/view` | Interface | `ViewInterface`, template rendering |
| `marko/view-latte` | Driver | Latte template engine |
| `marko/view-twig` | Driver | Twig template engine |

### Filesystem

| Package | Type | Description |
|---------|------|-------------|
| `marko/filesystem` | Interface | `FilesystemInterface`, file operations; optional capability contracts `RangedReadInterface`, `TemporaryUrlInterface`, `DirectUploadInterface`, fetched with `FilesystemManagerInterface::capability()` |
| `marko/filesystem-local` | Driver | Local disk operations |
| `marko/filesystem-s3` | Driver | Amazon S3 and S3-compatible storage |

### Session

| Package | Type | Description |
|---------|------|-------------|
| `marko/session` | Interface | `SessionInterface`, session management |
| `marko/session-file` | Driver | File-based sessions |
| `marko/session-database` | Driver | Sessions in a database table, shared by several servers |

### Error Handling

| Package | Type | Description |
|---------|------|-------------|
| `marko/errors` | Interface | `ErrorHandlerInterface` |
| `marko/errors-simple` | Driver | Basic error logging |
| `marko/errors-advanced` | Driver | Pretty stack traces, suggestions |

### Broadcasting

| Package | Type | Description |
|---------|------|-------------|
| `marko/broadcasting` | Interface | `BroadcasterInterface`, `Channel`/`PrivateChannel`/`PresenceChannel`, `#[BroadcastChannel]` private and presence authorizers and `ChannelRegistry` |
| `marko/broadcasting-amphp` | Driver | Publishes through `marko/pubsub`; `broadcasting:serve` runs a native async SSE server on amphp/http-server (heartbeats, replay, signed tokens) |
| `marko/broadcasting-mercure` | Driver | Publishes to a Mercure hub (FrankenPHP built-in hub supported); subscriber JWTs and cookie |
| `marko/broadcasting-pusher` | Driver | Pusher HTTP API (Pusher, Soketi, Laravel Reverb) and the `/broadcasting/auth` endpoint; the only driver with presence channels |

### HTTP

| Package | Type | Description |
|---------|------|-------------|
| `marko/http` | Interface | `HttpClientInterface`, for outgoing requests |
| `marko/http-guzzle` | Driver | Guzzle HTTP client |
| `marko/cors` | Feature | CORS middleware |
| `marko/security` | Feature | CSRF protection and security headers middleware |
| `marko/ratelimiter` | Feature | `RateLimiterInterface` on top of `marko/cache`, `#[RateLimit]` middleware |
| `marko/sse` | Feature | Server-Sent Events responses |
| `marko/api` | Feature | JSON API resources and collections |
| `marko/webhook` | Feature | Sending and receiving signed webhooks |
| `marko/health` | Feature | `/health` endpoint with configurable checks |

### Page Cache

| Package | Type | Description |
|---------|------|-------------|
| `marko/page-cache` | Interface | `PageCacheInterface`, full-page cache middleware and attributes |
| `marko/page-cache-file` | Driver | File-based page cache |
| `marko/page-cache-entity` | Bridge | Purges page cache tags when an entity is saved or deleted |

### Authentication and Authorization

| Package | Type | Description |
|---------|------|-------------|
| `marko/authentication` | Feature | Guards, user providers, login, password reset, email verification |
| `marko/authentication-database` | Driver | Database storage for password reset and remember-me tokens |
| `marko/authentication-token` | Feature | Token guard with personal access tokens |
| `marko/authentication-two-factor` | Feature | TOTP codes, recovery codes and the login challenge |
| `marko/authentication-passkey` | Feature | Passkey (WebAuthn) sign-in and passkey management |
| `marko/authorization` | Feature | `GateInterface`, policies and the `#[Can]` attribute |

### Encryption

| Package | Type | Description |
|---------|------|-------------|
| `marko/encryption` | Interface | `EncryptorInterface` |
| `marko/encryption-openssl` | Driver | OpenSSL (AES-256-GCM) encryption |

### Admin

| Package | Type | Description |
|---------|------|-------------|
| `marko/admin` | Interface | Admin sections, menu items and dashboard widgets that modules contribute |
| `marko/admin-auth` | Feature | Admin users, roles, permissions and the admin guard |
| `marko/admin-api` | Feature | JSON endpoints for the admin area |
| `marko/admin-panel` | Feature | Server-rendered admin UI; needs one of the template packages |
| `marko/admin-panel-latte` | Templates | Latte templates for `marko/admin-panel` |
| `marko/admin-panel-twig` | Templates | Twig templates for `marko/admin-panel` |

### Frontend and Forms

| Package | Type | Description |
|---------|------|-------------|
| `marko/vite` | Feature | Vite manifest and dev server tags, plus `vite()`, `vite_asset()` and `vite_preload()` template functions |
| `marko/inertia` | Feature | Inertia.js protocol, shared props and server-side rendering |
| `marko/inertia-react` | Companion | React defaults for `marko/inertia` |
| `marko/inertia-svelte` | Companion | Svelte defaults for `marko/inertia` |
| `marko/inertia-vue` | Companion | Vue defaults for `marko/inertia` |
| `marko/layout` | Feature | Pages composed from `#[Component]` classes and slots |
| `marko/forms` | Feature | Form round trips: flashed validation errors, old input and template helpers |

### Media

| Package | Type | Description |
|---------|------|-------------|
| `marko/media` | Interface | Uploads, `Media` entity, attachments and `ImageProcessorInterface` |
| `marko/media-gd` | Driver | GD image processing |
| `marko/media-imagick` | Driver | ImageMagick image processing |

### Notifications

| Package | Type | Description |
|---------|------|-------------|
| `marko/notification` | Feature | Notifications and their channels |
| `marko/notification-database` | Driver | Database storage for notifications |

### Pub/Sub

| Package | Type | Description |
|---------|------|-------------|
| `marko/pubsub` | Interface | `PublisherInterface`, `SubscriberInterface` |
| `marko/pubsub-redis` | Driver | Redis pub/sub |
| `marko/pubsub-pgsql` | Driver | PostgreSQL `LISTEN`/`NOTIFY` |
| `marko/amphp` | Support | Event loop runner and the `pubsub:listen` command |

### Translation

| Package | Type | Description |
|---------|------|-------------|
| `marko/translation` | Interface | `TranslatorInterface`, `TranslationLoaderInterface` |
| `marko/translation-file` | Driver | Translations from PHP files in `lang/` |

### Other Packages

| Package | Type | Description |
|---------|------|-------------|
| `marko/clock` | Feature | PSR-20 `SystemClock` bound to `Psr\Clock\ClockInterface`; `FakeClock` lives in `marko/testing` |
| `marko/hashing` | Feature | Password hashing |
| `marko/process` | Feature | `ProcessRunnerInterface`: run an external command, capture its output, limit its time; `FakeProcessRunner` lives in `marko/testing` |
| `marko/validation` | Feature | Input validation |
| `marko/validation-database` | Driver | Database lookups for the `Exists` and `Unique` validation rules |
| `marko/pagination` | Feature | Offset and cursor pagination |
| `marko/search` | Feature | Entity search with a database driver included; other engines plug in as drivers |
| `marko/scheduler` | Feature | Scheduled tasks run from one cron entry |
| `marko/redis` | Support | Named Redis connections, used by `marko/cache-redis` and `marko/queue-redis` |
| `marko/framework` | Metapackage | Bundles common packages |
| `marko/skeleton` | Template | Application template for `composer create-project` |

### Development and Testing

| Package | Type | Description |
|---------|------|-------------|
| `marko/testing` | Tool | Fakes, expectations, `TestClient` and `TestDatabase` |
| `marko/devserver` | Tool | `marko up`: PHP server, Docker services and frontend build together |
| `marko/debugbar` | Tool | Debug toolbar and request profiler |

### AI Development Tooling

| Package | Type | Description |
|---------|------|-------------|
| `marko/codeindexer` | Tool | Static analysis indexer — attributes, configs, templates, translations into a cached symbol table |
| `marko/lsp` | Tool | Language Server Protocol implementation — Marko-aware completions, diagnostics, navigation; reads the codeindexer index |
| `marko/mcp` | Tool | MCP server exposing Marko codebase introspection to AI agents; reads the codeindexer index, with optional docs-search and runtime tools |
| `marko/claude-plugins` | Tool | Claude Code marketplace and plugins (marko-skills, marko-lsp, marko-mcp) for AI-assisted development |
| `marko/devai` | Tool | One-command installer that wires MCP + LSP + skills into six coding agents; requires `marko/docs` (driver is the user's choice) |

### Documentation Search

| Package | Type | Description |
|---------|------|-------------|
| `marko/docs` | Interface | `DocsSearchInterface` — contract for searching Marko documentation; ships no driver |
| `marko/docs-fts` | Driver | Lexical search driver — SQLite FTS5/BM25; no model required |
| `marko/docs-markdown` | Content | Canonical Marko docs content as a Composer module; the marko.build site symlinks to it and the search driver indexes it |

### Application Server

| Package | Type | Description |
|---------|------|-------------|
| `marko/roadrunner` | Driver | RoadRunner application server driver — serves the application from one long-running worker process instead of a new process per request |

---

## Naming Conventions

### Single Naming Standard

Marko uses Composer naming conventions everywhere. One name, one format, no translation between systems.

| Element      | Format              | Example                 |
|--------------|---------------------|-------------------------|
| Package name | `vendor/package`    | `marko/database`        |
| Module name  | `vendor/package`    | `acme/blog`             |
| Namespace    | PSR-4 from Composer | `Acme\Blog\Controllers` |
| Directory    | Matches Composer    | `vendor/acme/blog/`     |

### Consistency

The Composer package name is the module name. The directory structure matches. The namespace follows PSR-4. One convention everywhere eliminates confusion.

---

## Directory Structure

### Three Top-Level Directories

```
vendor/     # Packages installed via Composer
modules/    # Packages installed manually (git clone, zip, shared code)
app/        # Your application code
```

Clear purpose for each. No ambiguity.

### Vendor Directory

Contains all Composer-installed packages. Managed entirely by Composer. Don't edit files here directly.

```
vendor/
  marko/
    core/
    routing/
    database/
    database-mysql/
  acme/
    blog/
```

### Modules Directory

Contains third-party modules not installed via Composer. Use this for:

- Private client work meant to be extensible
- Internal company modules shared among multiple projects
- Downloaded modules from forums or repositories
- Rapid prototyping before publishing to Packagist
- Learning and experimentation

```
modules/
  our-shared-module/
    custom-checkout/
      composer.json
      module.php      # Optional
      src/
  internal/
    company-auth/
      composer.json
      module.php      # Optional
      src/
```

### App Directory

Contains your application modules. `app` is your vendor namespace.

```
app/
  blog/
    composer.json
    module.php        # Optional
    src/
  admin/
    composer.json
    src/
  rest-api/
    composer.json
    module.php        # Optional
    src/
```

### Override Priority

When the same thing is defined in multiple places, later directories win:

1. `vendor/` (lowest priority)
2. `modules/` (middle priority)
3. `app/` (highest priority - always wins)

Config has one more tier: the project-root `config/` directory sits above `app/` and wins over every module's config (see Module Configuration).

### Module Internal Structure

Each module follows the same structure:

```
module-name/
  composer.json        # Package metadata (required) - name, version, require
  module.php           # Marko-specific config (optional) - enabled, sequence, bindings
  src/                 # PHP source code
    Controllers/
    Models/
    Services/
    Plugins/
    Observers/
  config/              # Module configuration files
  resources/           # Views, translations, assets
  database/            # Migrations, seeders
  tests/               # Module tests
```

---

## Module System

### Everything Is a Module

There is no distinction between "framework code," "vendor packages," and "application code." Everything is a module. Your application is modules. Vendor code is modules. Even the core code for Marko is a module. The same rules apply everywhere.

### Module Configuration Split

Module configuration is split between two files with clear responsibilities:

**composer.json (required)** - Standard Composer package metadata:
- `name` - Package name (vendor/package format)
- `version` - Semantic version
- `require` - Dependencies

**module.php (optional)** - Marko-specific configuration:
- `enabled` - Whether module is active (default: true)
- `sequence` - Load order hints (after/before other modules)
- `bindings` - Interface → implementation mappings
- `fallbacks` - Interface → backup implementation mappings, used only when no module binds the interface (see Fallbacks in the Dependency Injection section)
- `arguments` - Constructor argument substitution by class and parameter name; unlisted parameters still autowire (see Dependency Injection section)
- `singletons` - Shared instances (see Dependency Injection section)
- `boot` - Closure that runs after all bindings and fallbacks are registered (its parameters are injected)
- `shutdown` - Closure that runs in `Application::shutdown()`, in reverse load order, to undo what `boot` set up (its parameters are injected)
- `globalMiddleware` - Global HTTP middleware classes
- `discovery` - Discovery cache contributors (`DiscoveryCacheContributorInterface`) that store this package's own discovery results in the discovery cache
- `plugins` - Plugin order lists and per-method on/off switches, by target class and method (see Plugin System)
- `disabledPlugins` / `enabledPlugins` - Plugin classes to turn off or on everywhere

This split keeps standard PHP metadata in the standard location (composer.json) while Marko-specific config lives in module.php. A minimal module only needs a composer.json with a `name` field and `extra.marko.module: true`. An unknown key in module.php throws a `ModuleException`.

### Module Discovery

The framework automatically discovers modules by scanning for `composer.json` files that set `extra.marko.module: true`:

1. `vendor/*/*/` - Two levels deep (e.g., `vendor/marko/core/composer.json`)
2. `modules/**/` - Recursive (any depth)
3. `app/*/` - One level deep (e.g., `app/blog/composer.json`)

No manual registration required. Just drop a module in the right place and it's discovered. An `app/` folder that has a `module.php` or a `src/` directory but not the flag fails the boot, unless it sets `extra.marko.module: false`.

### Module States

- **Enabled**: Module is loaded and active (default)
- **Disabled**: Module is installed but not loaded (set `enabled => false` in manifest)

### Dependency Resolution

Modules declare their dependencies in the `require` of their composer.json. The framework:

1. Builds a dependency graph from all module manifests
2. Detects circular dependencies (error if found)
3. Performs topological sort to determine load order
4. Respects explicit sequence hints (after/before)

### Conflict Handling

If two modules conflict (e.g., two `vendor/` modules bind the same interface, or declare a fallback for it while nothing binds it), the framework throws a loud error with details about the conflict and how to resolve it. Between sources there is no conflict: `app/` overrides `modules/`, which overrides `vendor/`. A binding always beats a fallback.

---

## Package Architecture

### Package Internal Structure

Each package follows this structure:

```
package-name/
  src/                    # PHP source code (PSR-4 root)
    Attributes/           # PHP attributes (#[Plugin], #[Observer], etc.)
    Contracts/            # Interfaces (service contracts)
    Exceptions/           # Package-specific exceptions
    ...                   # Domain-specific directories
  config/                 # Default configuration files
  tests/
    Unit/                 # Unit tests (mirrors src/ structure)
    Feature/              # Integration tests
  composer.json           # Package metadata (required) - name, version, require
  module.php              # Marko config (optional) - enabled, sequence, bindings, ...
```

### Interface/Implementation Split

Marko packages follow a consistent pattern: base packages define interfaces, driver packages provide implementations.

### The Pattern

```
marko/database        # Interfaces and the code all drivers share
marko/database-mysql  # MySQL implementation, requires marko/database
marko/database-pgsql  # PostgreSQL implementation, requires marko/database
```

### How It Works

1. **Base package** (`marko/database`) defines interfaces like `ConnectionInterface`, `QueryBuilderInterface`
2. **Driver packages** (`marko/database-mysql`) require the base package and bind implementations to those interfaces
3. Installing a driver automatically pulls in the base package via Composer
4. Installing only the base package results in a loud error at runtime explaining that a driver is needed

### Standard Package Splits

| Base Package     | Driver Packages                                     |
|------------------|-----------------------------------------------------|
| `marko/database` | `marko/database-mysql`, `marko/database-pgsql`, `marko/database-sqlite` |
| `marko/cache`    | `marko/cache-array`, `marko/cache-file`, `marko/cache-redis` |
| `marko/view`     | `marko/view-latte`, `marko/view-twig`               |
| `marko/errors`   | `marko/errors-simple`, `marko/errors-advanced`      |
| `marko/queue`    | `marko/queue-sync`, `marko/queue-database`, `marko/queue-redis`, `marko/queue-rabbitmq` |

### Metapackages

`marko/framework` bundles the common packages for convenience: core, routing, cli, errors, errors-simple, config, hashing and validation. Database, cache, session and the other packages that need a driver are only suggested; you pick them.

Using a metapackage is optional. You can always require packages individually for full control.

### Swapping Implementations

To replace a bundled package:

1. Use Composer's `replace` directive to tell Composer you're providing that package yourself
2. Require your alternative package
3. Your alternative binds the same interfaces

---

## Engine-Specific Template Siblings

### The Problem

UI packages that ship templates must pick a template engine — and that choice locks every consumer into that engine. Naive alternatives don't scale:

- **Bundle all engines in one package**: One package grows indefinitely, ships code most users never need, and every engine update touches the same repo.
- **Subdirectory-per-engine**: Still one install, still one dependency graph, and the "which templates does my engine actually use?" question becomes implicit rather than explicit.

The framework needs a first-class answer.

### The Pattern

Split UI packages into two layers:

- **`marko/{module}`** — PHP code only (controllers, services, routes). Engine-agnostic. Ships no templates.
- **`marko/{module}-{engine}`** — Templates only, one package per supported engine. For example: `marko/admin-panel-latte`, `marko/admin-panel-twig`.

Engine siblings declare their relationship in `composer.json`:

```json
{
    "name": "marko/admin-panel-latte",
    "extra": {
        "marko": {
            "templates_for": "marko/admin-panel"
        }
    },
    "require": {
        "marko/admin-panel": "*",
        "marko/view-latte": "*"
    }
}
```

The `extra.marko.templates_for` key is the canonical signal. `ModuleTemplateResolver` reads it when it looks up a template.

Engine siblings do **not** need Composer `conflict` declarations against each other. Installing both `marko/admin-panel-latte` and `marko/admin-panel-twig` is harmless — the resolver routes to the right templates based on the configured view extension, and Marko's DI-level detection handles any actual interface conflicts at the driver layer.

### How Resolution Works

`ModuleTemplateResolver` searches two locations when a controller asks for a template:

1. The parent module's own `resources/views/` directory.
2. Any installed module that declares `templates_for: marko/{parent}`.

The first match wins, in this order: by source (`app/`, then `modules/`, then `vendor/`); within one source, the module itself before the modules that supply its templates with `templates_for`; still equal, the module that loads later. `Marko\Core\Module\ModulePriority` defines the source order, and config uses it too. A full module name (`acme/blog::...`) searches the module with exactly that name first, then the rest in this order.

Controllers reference templates using the parent module's namespace regardless of which engine sibling is installed:

```php
// In marko/admin-panel — works whether latte or twig sibling is installed
return $this->view->render('admin-panel::dashboard/index');
```

The abstraction is preserved. Controllers never know which engine is in use.

### When to Use This Pattern

Use the engine-sibling pattern for **reusable, shipped UI modules** where the maintainer cannot predict the consumer's engine choice.

Good candidates:

- `marko/admin-panel` — ships an admin UI usable by any Marko application
- Future admin dashboards, form builders, debug bars
- Any package intended for Packagist where consumers are unknown

The test is simple: *could this package end up in 10 different applications that each chose a different template engine?* If yes, use the sibling pattern.

### When NOT to Use This Pattern

**application-specific modules should hard-depend on their engine and ship templates directly.**

```
app/blog/          — your team chose Latte; use Latte, ship .latte files, done
app/admin/         — same project, same engine choice, same answer
```

Multi-engine packaging is overhead with zero benefit when there is only one consumer and that consumer has already chosen an engine. Introducing siblings here adds Composer packages, CI pipelines, and template translation work for no practical gain.

Rule of thumb: if the module lives in `app/` or `modules/`, don't use the sibling pattern.

### Trade-offs

**Costs:**

- Each engine sibling is a separate Composer package to maintain (its own `composer.json`, tests, release cycle).
- Adopting a new core template engine requires writing template translations for every existing UI module before the new engine is usable with shipped UI packages.

**Benefits:**

- Genuine engine choice for consumers — they install the sibling that matches their stack.
- Upholds the framework principle of "explicit over implicit": the dependency on a specific engine lives in the sibling, not buried inside the core UI module.

**Realistic scale:**

The mainstream PHP template engine ecosystem is small. Expect 2–3 engines (Twig, Latte, and possibly Blade) as a realistic ceiling. Beyond that, the maintenance math becomes a liability. The `CrossEngineTemplateParityTest` makes this concrete — it is a real commitment, not a suggestion.

### The Parity Test

`marko/view` ships `CrossEngineTemplateParityTest`, a mechanical build gate that enforces template parity across all registered core engines.

**What it does:** For every UI module that ships an engine sibling for *any* core engine, the test asserts that siblings exist for *all* core engines. Adopting a new engine without translating templates for every existing UI module fails the build.

**Why this matters:** Parity is not optional. A consumer choosing Twig must be able to install every shipped UI module, not just the ones someone happened to translate. The test turns "we should do this" into "we must do this before merging."

Contributors adding a new core engine driver should expect to write sibling templates for all existing UI modules — the test will tell them exactly which ones are missing.

---

## Dependency Injection

### Constructor Injection Everywhere

All dependencies are injected via constructor. Explicit dependencies make code testable, readable, and maintainable.

Queue jobs are the exception: a job is stored with its constructor values, so it takes only data there and type-hints its services as parameters of `handle()` and `failed()`. The container passes them in for each run.

### Autowiring

The container reads constructor signatures and automatically resolves dependencies. No manual wiring needed for simple cases.

### Bindings

Bindings tell the container what to create when something requests an interface. Defined in `module.php`.

**Simple bindings** map an interface to a class. The container autowires the class (reads its constructor, resolves params automatically):

```php
'bindings' => [
    UserRepositoryInterface::class => UserRepository::class,
],
```

**Closure bindings** are for when a simple class mapping isn't enough — when you need custom build logic, like calling a method on another service or choosing between classes:

```php
'bindings' => [
    // Can't express "call a method on another service" as a class mapping
    GuardInterface::class => function (ContainerInterface $container): GuardInterface {
        return $container->get(AuthManager::class)->guard();
    },
],
```

**A config value for the constructor is not a reason for a closure.** Bind the interface to the class and set the value with `arguments`, so the container still builds the class and Preferences and plugins apply:

```php
'bindings' => [
    PasswordHasherInterface::class => BcryptPasswordHasher::class,
],
'arguments' => [
    BcryptPasswordHasher::class => [
        'cost' => fn (ContainerInterface $container): int => $container->get(AuthConfig::class)->bcryptCost(),
    ],
],
```

**Building with `new`, `arguments` or `make()`:**

| What you are building | How |
|---|---|
| A service: a driver, connection, formatter, guard, mailer, or anything else behind an interface, with values from config | bind the class and set the values with `arguments`; a factory calls `$container->get()` |
| The same, with values known only at runtime | `ObjectFactoryInterface::make()` |
| A value: an entity, message, record, paginator, config object or exception | `new`. Preferences do not apply to values |
| Anything that must work when the container does not, such as an error handler's formatters | `new` |

`ObjectFactoryInterface` (`Marko\Core\Container`) is implemented by `Container` and registered by `Application`. `make($class, $arguments)` builds a new instance with Preferences, plugins and `arguments` applied; values passed to it win. It throws for a class bound to a closure.

**Prefer simple bindings, then arguments, then closures.** If a class takes only type-hinted interfaces/classes as constructor params, it's autowirable — no closure needed. If most parameters autowire and one or two need a value, bind the interface to the class and set those with `arguments` (`'arguments' => [Gate::class => ['guard' => fn (ContainerInterface $c) => ...]]`). Only use a closure binding when the construction has real branching. A closure binding that calls `new Foo(...)` bypasses `Foo`'s arguments. Once a class has arguments, its constructor parameter names are public API.

### Fallbacks

`fallbacks` in `module.php` has the same values as `bindings` (a class name or a closure). The container uses a fallback only when no module binds the interface. Any binding beats any fallback, at any priority and in any load order. Among fallbacks, the priority rule applies (`app/`, then `modules/`, then `vendor/`). Two fallbacks at the same priority throw a `BindingConflictException`, but only when no binding or higher-priority fallback outranks them.

Use `bindings` when the module chooses the implementation, and `fallbacks` when it only provides a backup. If unsure, use `bindings`. `marko/errors-simple` declares `SimpleErrorHandler` as a fallback, and `marko/errors-advanced` binds `AdvancedErrorHandler`, so `marko/errors-simple` does not need to know about it.

`BindingRegistry` registers in two passes, both highest priority first: every module's `bindings` and `singletons`, then every module's `fallbacks`. A winning fallback is registered with `Container::bind()`, so `get()`, `has()`, Preferences on the bound class, plugins and a list-style `singletons` entry work as for a binding. A map-style `singletons` entry is a binding; a list-style entry only shares. The `arguments` of a class a fallback names apply as for a binding. The two defaults bound in `Application` (`ConfirmationPrompterInterface`, `SleeperInterface`) lose to every binding and every fallback.

### Singletons

By default, the container creates a new instance every time something asks for a class. Singletons tell the container: **build it once, then reuse that same instance for every subsequent request.**

**Key-value format** — binds and shares in one step. Use this for simple interface → implementation mappings that should be shared:

```php
'singletons' => [
    SessionInterface::class => Session::class,
],

// Equivalent to writing both:
// 'bindings'   => [SessionInterface::class => Session::class],
// 'singletons' => [SessionInterface::class],
```

**List-style format** — only marks as singleton. The container already knows how to build the class (from a `bindings` closure or via autowiring). You're just saying "only build it once":

```php
'bindings' => [
    // Closure binding — container needs custom logic to build this
    GuardInterface::class => function (ContainerInterface $container): GuardInterface {
        return $container->get(AuthManager::class)->guard();
    },
],
'singletons' => [
    AuthManager::class,      // Autowirable concrete class — just share it
    GuardInterface::class,   // Has a closure binding above — don't re-run the closure, reuse the result
],
```

Why not use key-value for `GuardInterface`? Because key-value (`GuardInterface::class => SomeClass::class`) would replace the closure with a simple class mapping, losing the custom build logic.

**When singletons matter:** Any service that holds state across the request must be a singleton. For example, if a boot callback registers policies into a `PolicyRegistry`, that registry must be a singleton — otherwise boot writes to one instance and request handlers get a different, empty one.

### Resettable Singletons and Long-Running Processes

A singleton that caches per-request state (the current session, the authenticated user, a sticky read/write routing flag) is harmless under PHP-FPM, where the process ends after each request. Under a long-running process — a worker or event loop reusing one PHP process across many requests — the same state leaks across requests unless something clears it, which is a cross-user data leak (one user's session or identity bleeding into another user's request).

Any singleton with this shape should implement `Marko\Core\Contracts\ResettableInterface`:

```php
interface ResettableInterface
{
    public function reset(): void;
}
```

`reset()` must be non-destructive — it clears the instance's in-memory per-request tracking without destroying anything persisted (e.g. resetting a session service forgets which session it was serving, it does not delete the stored session). A long-running process calls `Marko\Core\RequestStateResetter::reset()` before each request. It finds what to reset through `ContainerInterface::resolvedInstances()`, which returns only instances the container has already built — never triggering resolution — instead of requiring a hardcoded list. A resettable service behind a plugin wrapper is reset too. Only shared instances are found, so a service with per-request state must be a singleton or be reset by one, as `AuthManager` does for its guards.

Current implementors: `UploadedPathRegistry` and `LoggedExceptions` (`marko/core`), `Session` (`marko/session`), `CsrfTokenManager` (`marko/security`), `Debugbar` (`marko/debugbar`), `AuthManager`, `CurrentRequest`, `SessionGuard` and `RequestCookieJar` (`marko/authentication`), `CurrentRequest` and `TokenGuard` (`marko/authentication-token`), `ActiveRequest` (`marko/routing`), `ReadWriteConnection` (`marko/database-readwrite`), `MySqlConnection` (`marko/database-mysql`), `PgSqlConnection` (`marko/database-pgsql`), `SqliteConnection` (`marko/database-sqlite`), `Inertia` (`marko/inertia`), and `Translator` (`marko/translation`).

### Preferences

Preferences replace one concrete class with another globally. Unlike bindings (interface → implementation), preferences swap class → class. Bind interfaces, prefer classes.

Use the `#[Preference]` attribute on the replacement class to declare what it replaces. A `#[Preference]` whose `replaces` is an interface throws a `PreferenceConflictException` at discovery, live and in `discovery:cache`. The message shows the `bindings` line to write instead. A `replaces` that names a class that does not exist throws the same exception, unless the module lists that class's package under `suggest` and the package is not installed: then the Preference is skipped and `discovery:cache` lists it. The same `suggest` rule covers the classes that `module.php` plugin lists and switches name. `SuggestedPackageMatcher` matches a `Marko\` class by its package name, and any other class by its first two namespace segments (`Acme\GiftWrap\...` is `acme/gift-wrap`).

### Resolution Order

When resolving a dependency:

1. Return the shared instance for the requested name, if there is one
2. Check for a preference on the requested name (chains are followed to the last replacement)
3. Check for a binding (module bindings: app overrides modules overrides vendor). A closure binding ends the search
4. Check for a fallback, which is registered as a binding in the container only when no module binds the interface
5. If the binding or fallback names a class, check for a preference on that class. Only a closure binding of the replacement is used; a class binding on the replacement is not followed
6. If the class that is finally built has an attribute implementing `BuildsInstanceInterface` (such as `#[ConfigSection]`), the attribute builds it and the result is shared. Attributes of parent classes do not count
7. Autowire

Shared instances are keyed by the requested name, so an interface and its class are separate instances.

### Conflict Handling

If two modules of the same source (both in `vendor/`, for example) bind the same interface, the framework throws a `BindingConflictException`. No silent "last one wins" behavior. Resolve it by binding the interface in a higher-priority module, or by removing one of the bindings. A package whose binding is only a backup should declare it under `fallbacks`. A Preference on the interface does not resolve it: that is a `PreferenceConflictException`, because Preferences replace classes.

If two modules of the same source declare a fallback for the same interface and nothing binds it, the framework throws a `BindingConflictException` naming both. Bind the interface in an app module.

### Environment-Specific Bindings

For cases where different environments need different implementations (e.g., a mock payment gateway in development vs a real one in production), use the `boot` callback in `module.php` to conditionally register bindings. Ask the injected `Marko\Core\Environment\AppEnvironment` which environment it is, not `$_ENV`: it reads `MARKO_ENV`, then `APP_ENV`, accepts the short names (`dev`, `local`) and answers `production` when neither is set.

Boot callbacks support auto-injection: any dependency registered in the container can be type-hinted as a parameter, and the container resolves it automatically. Use `ContainerInterface` when you need dynamic binding, or type-hint other dependencies directly:

```php
// module.php
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Environment\AppEnvironment;

return [
    'bindings' => [
        // Default binding used in all environments
        PaymentGatewayInterface::class => StripePaymentGateway::class,
    ],
    'boot' => function (ContainerInterface $container, AppEnvironment $appEnvironment): void {
        // Override for development only
        if ($appEnvironment->isDevelopment()) {
            $container->bind(
                PaymentGatewayInterface::class,
                MockPaymentGateway::class,
            );
        }
    },
];
```

Any registered dependency can be type-hinted directly — not just `ContainerInterface`:

```php
'boot' => function (HealthCheckRegistry $registry, MetricsCollector $metrics): void {
    $registry->register($metrics->asHealthCheck());
},
```

Both styles are valid. Use `ContainerInterface` when you need to call `bind()` or `get()` dynamically. Type-hint specific dependencies when you only need to call methods on them.

Boot callbacks run after all module bindings are registered, so `$container->bind()` in a boot callback overrides the static binding from the same module. This keeps the override explicit and visible in the module's own configuration.

**When to use this pattern:**
- You need a completely different implementation class per environment (mock vs real)
- The behavior difference can't be achieved through configuration values alone

**When NOT to use this pattern — use config instead:**
- Different API endpoints per environment → use a config file that reads `Marko\Config\Env`
- Enabling/disabling features → use config flags
- Different credentials → use environment variables in config files

```php
// WRONG - don't use boot callbacks for config-level differences
'boot' => function (ContainerInterface $container, AppEnvironment $appEnvironment): void {
    if ($appEnvironment->isDevelopment()) {
        $container->bind(MailerInterface::class, SandboxMailer::class);
    }
},

// RIGHT - same mailer class, different config per environment
// config/mail.php
use Marko\Config\Env;

return [
    'host' => Env::string('MAIL_HOST', 'localhost'),
    'port' => Env::int('MAIL_PORT', 1025, Range::between(1, 65535)),
];
```

The principle: keep DI deterministic whenever possible. The container should wire the same way across environments, with behavior differences driven by configuration. Reserve boot callback overrides for the rare case where you genuinely need a different class.

---

## Plugin System

### Purpose

Plugins modify the behavior of any public method without touching source code. This enables extending vendor code cleanly.

### Two Plugin Types Only

Marko supports only two plugin types:

1. **Before**: Runs before the original method. Return `null` to pass through, return an `array` to modify the arguments passed to the original method, or return any other non-null value to short-circuit (skip the original method entirely).
2. **After**: Runs after the original method. Can modify the return value. When multiple after plugins target the same method, each after plugin's return value is passed as `$result` to the next after plugin in run order (chaining).

### No Around Plugins

Marko intentionally does not support around plugins. If you need to completely replace a method's behavior, use a Preference on the class instead. This keeps the call stack clean and makes the intent explicit.

### Plugin Order and On/Off

`#[Before]` and `#[After]` take only `method`. Order and on/off are set in `module.php`. `PluginArranger` (`Marko\Core\Plugin`) resolves both, for live boot and for the cache compiler.

```php
'plugins' => [
    OrderService::class => [            // the plugin's target, or the class whose plugins a list orders
        'place' => [
            'before' => [FraudCheckPlugin::class, OtherPlugins::class, ReserveStockPlugin::class],
            'after' => [OtherPlugins::class, ReceiptPlugin::class],
            'disabled' => [GiftNotePlugin::class],
            'enabled' => [LoyaltyPlugin::class],
        ],
    ],
],
'disabledPlugins' => [TrackingPlugin::class],
'enabledPlugins' => [PointsPlugin::class],
```

- Plugins no list names run at the `OtherPlugins::class` marker, ordered `vendor`, `modules`, `app`, then module load order, then class name. Two plugins on one method are never an error
- An object runs the plugins of every target it has: its plugged interfaces, the class it is bound under, and its own class (`PluginRegistry::getPluginTargets()`). Each plugin method runs once per call. The plugins of one target stay together; targets go parent interface before child, interfaces before classes, bound class before real class, and unrelated interfaces by their first plugin on the method in the order above. `PluginTargetOrder` holds that rule for the registry and `plugin:list`
- A list on a class is optional and orders every plugin that runs on that method of the class, also those of its interfaces (`PluginArrangement::inClassOrder()`). It beats an interface's list for that class whatever the tiers, and plugins at its marker keep the default order. The list of the real class beats that of the bound class. A replaced class's list also applies to its replacement
- `disabled` and `enabled` name the target the plugin is registered under. Under a class, naming a plugin of its interface throws `switchOfInterfacePlugin`
- Per method and timing, the list of the highest tier wins and replaces the others; lists are never combined, and only the winner is checked. Two lists in the winning tier stop the boot
- On/off: per plugin and method, only the highest tier with a statement counts. Within a module a per-method statement beats a whole-plugin one. Modules of that tier that disagree stop the boot, as does one module saying both at one level
- Off beats a place in a list. A plugin that is off is not registered
- A winning list needs exactly one marker. An entry that is missing, is not a plugin, or does not act there throws a `PluginException`. Entries are dropped without an error for a missing class of a suggested package that is not installed, a skipped plugin file, or a plugin of a disabled module
- On a target a Preference replaces, lists under the old and new class name are lists for the same method
- A framework package ships a list only when the wrong order breaks something (`marko/queue`, `marko/mail`)
- `marko plugin:list [Class|Class::method]` shows each method's plugins in run order, who placed or disabled them, and the replaced lists. Under a class it includes the plugins of its interfaces, marked `from`; a class with plugins only on its interfaces must be named in full

### Plugin Discovery

Plugins are discovered via the `#[Plugin]` attribute on classes. Methods with `#[Before]` or `#[After]` attributes are interceptors. The method name determines which target method is intercepted — a method named `save()` with `#[Before]` intercepts `save()` on the target. Use `#[Before(method: 'targetMethod')]` to target a specific method when the plugin method has a different name. Before plugins have three return behaviors: `null` (pass through), `array` (modify arguments), or any other non-null value (short-circuit). The array is the full list of arguments in the target's order; there is no form keyed by parameter name. After plugins receive the result and must return the (possibly modified) result; when multiple after plugins target the same method they chain — each one's return value becomes the next one's input.

### Hooks Must Name a Real Method

`PluginRegistry::register()` throws a `PluginException` (`hookOnMissingMethod`) at boot, live and cached, and `marko discovery:cache` fails, for a hook that can never run: the target class or interface has no method with that exact name (compared with its case; `__call()` does not count; a method only a subclass, an implementation or a Preference declares does not count, so target that class), or the method is protected, private, static or the constructor. The message names the plugin, the hook, and the target, and says when the name is a public property (plugins intercept methods, not properties). The suggestion is only "Did you mean save()?" with the fix ("Rename the plugin method, or use #[After(method: 'save')]", or "Correct it to method: 'save'" when the hook sets `method:`) when a method that can be hooked has a similar name and the name is not a public property. Similar means at most two edits ignoring case, with three letters of the longer name unchanged, or the hooked name with a leftover `before` or `after` prefix (`beforeSave` for `save()`, which wins over any other match). Two names with different accessor prefixes (`get`, `set`, `is`, `has`, `can`), such as `getName` and `setName`, are never similar. Otherwise it is the longer advice. That advice names the closest method only when the name is a public property. A common cause is a plugin method `beforeSave()` without `method: 'save'`, which hooks a method called `beforeSave`.

### Interface Targets Keep the Target's Other Interfaces

When a plugin targets an interface, the container returns a generated wrapper around the real object. The wrapper implements the plugged interface and also the other interfaces of the concrete class behind it, so `instanceof` checks on a plugged service keep working (a plugin on `ConnectionInterface` does not stop the connection being a `TransactionInterface`). Only methods with plugins go through the plugin chain, including those of the other plugged interfaces; other methods of those interfaces are passed straight to the real object.

An interface is left out of the wrapper when it cannot be reproduced exactly: it is a PHP built-in interface, it has a property that clashes with a different declaration of the same property on an interface the wrapper already implements (or between two parents of that interface), it declares a constructor, static, by-reference-returning or `static`-returning methods, a method named like one the interceptor uses itself, or its methods or constants clash with another interface's. Code that must reach the real object can still use `PluginInterceptedInterface::getPluginTarget()`.

A class with plugins of its own is always handed out as a subclass, also when an interface is asked for, because a wrapper is not an instance of it. Plugins on a parent class of the object do not run, apart from the bound class and Preferences.

A method of the plugged interface with a by-reference parameter or a by-reference return cannot be hooked: `PluginRegistry::register()` throws a `PluginException` at boot, because plugins work on values. Other methods can be hooked, and the by-reference method still works through the wrapper. A method that returns `static` gives back an interceptor, so plugins keep running in a fluent chain; if the target returns a copy of itself, the copy is wrapped too. The wrapper declares the properties of the plugged interface and of the other interfaces it implements, and passes reads and writes to the real object; plugins do not run for properties.

For an object whose class has no plugins of its own, the wrapper is returned only when the requested type is one it implements. When the class itself, or an interface the wrapper leaves out, is requested, the container returns a generated subclass of the real object's class instead, so the result is an instance of what was asked for. The subclass holds a copy of the object's state and runs the plugins of all its targets (`PluginInterceptedInterface::getPluginTargetClasses()`, a list); `getPluginTarget()` returns the original. Calls the subclass makes to its own hooked methods go through the plugin chain, as with a plugin on a class. Readonly classes get a readonly subclass. A class that cannot be extended (final, anonymous, extending a PHP built-in class, with a final hooked method, an object default, a by-reference parameter or return, a `never` return, or a method or property name the interceptor reserves) gets the wrapper even when requested by name, without an exception. The exception is a final class asked for an interface the wrapper leaves out: that throws a `PluginException` (`finalClassLosesInterface`) that says to remove `final`. Asking for a plugged interface the wrapper implements, or for the final class by name, still gives the wrapper; code that declares the final class as its type gets a `TypeError` from PHP. `InterceptorClassGenerator::canExtend()` makes this decision.

A plugged interface cannot be wrapped when it declares a static method, a constructor or a method whose name the interceptor uses itself (such as `getPluginTarget()`), and a class that needs a subclass cannot have a non-private method or property with such a name. The generator throws a `PluginException` that names it (`cannotWrapInterfaceMethod`, `reservedMemberName`) when it builds the interceptor, at the first request for the service.

Plugins run on the object a closure binding returns, whatever name the closure is bound under (another class, an interface without plugins or a plain name). All plugins of the object's class and interfaces run, and those of the class the closure is bound under. When the interceptor could not be used as what was asked for and the class cannot be extended, or a closure bound under another name returns a class that cannot be extended (final or anonymous, for example) for a class with plugins, the container throws a `PluginException` (`cannotInterceptReturnedObject`). A closure should build the object rather than return a shared one, because a subclass interceptor holds a copy of its state. An interceptor the closure returns is handed back as it is when it already runs all those plugins, and is replaced otherwise (never wrapped a second time around a subclass), so a plugin runs once per call.

### The Intercepted Instance (`#[Subject]`)

Plugin methods do not receive the intercepted instance by default: a before plugin takes the target's arguments, an after plugin takes `$result` and then the arguments. A plugin that needs the instance it is running on marks its **first** parameter `#[Subject]`; the rest of the signature is unchanged.

```php
#[After(method: 'query')]
public function logQuery(
    #[Subject] ConnectionInterface $connection,
    array $result,
    string $sql,
    array $bindings = [],
): array {
    // ...
}
```

The subject is the object the application holds for that service (the interceptor the container returned), so calls made on it go back through the plugin chain: a plugin must not call the method it is hooked on. Use it when one plugin intercepts several live instances of the same target and has to tell them apart; for a singleton, injecting the target's interface through the plugin constructor still works. Misuse (not the first parameter, variadic or by-reference, on a non-hook method, a type that cannot hold the target) fails at discovery with a `PluginException`.

---

## Event System

### Purpose

Events decouple "something happened" from "react to it." Unlike plugins (which modify specific method behavior), events broadcast that something occurred and let any number of observers react.

### Dispatching Events

Any code can dispatch an event. An event is a class extending `Marko\Core\Event\Event`, dispatched through `EventDispatcherInterface::dispatch()`. Observers subscribe to an event class, so events are type-safe; there are no string-named events.

### Observers

Observers react to events. They are discovered via the `#[Observer]` attribute.

### Observer Priority

When multiple observers listen to the same event, priority determines execution order. Higher priority runs first.

### Async Observers

Observers can be marked as async. They are queued for later processing rather than running during the request. (Requires a queue module to be installed.)

### Events vs Plugins

| Use Events When...                       | Use Plugins When...                 |
|------------------------------------------|-------------------------------------|
| Multiple independent reactions needed    | Modifying specific method behavior  |
| Reactions are optional/decoupled         | Transformation is required          |
| You're broadcasting "something happened" | You're intercepting "do this thing" |
| Order of reactions doesn't matter much   | Execution order is critical         |
| Async processing is acceptable           | Synchronous modification needed     |

---

## Routing

### Attribute-Based Routes

Routes are defined via attributes on controller methods. No separate route files required.

### Route Attributes

- `#[Get(path)]` - GET request
- `#[Post(path)]` - POST request
- `#[Put(path)]` - PUT request
- `#[Patch(path)]` - PATCH request
- `#[Delete(path)]` - DELETE request
- `#[Head(path)]` - HEAD request (optional: HEAD falls back to the GET route, body removed)
- `#[Options(path)]` - OPTIONS request (optional: OPTIONS is answered automatically with 204 and `Allow`)

Each attribute accepts a path, an optional middleware array and an optional unique `name`. Class-level `#[RoutePrefix('/api/v1', namePrefix: 'api.v1.')]` prefixes paths and names. `#[RoutePrefix(config: 'admin.route_prefix')]` reads the prefix from config (an absolute static path; `/` adds nothing; with a literal prefix too, the config value comes first); the resolved path is stored in the discovery cache, so run `discovery:cache` again after changing it. `#[WithoutMiddleware]` (class or method) removes global or route middleware from a route; excluding middleware that is not in the stack fails at boot. A subclass of `#[Middleware]`, `#[WithoutMiddleware]`, `#[RoutePrefix]`, `#[DisableRoute]` or `#[InheritRoute]` works like the attribute itself (read through `RouteAttributeReader`): matching middleware attributes on one element merge in declaration order without duplicates, two prefix attributes on one class throw, and an attribute whose class cannot be found stops the boot (a missing Marko attribute with a `ModuleException` from core's `AttributeClassChecker`, on every class discovery loads; any other on a controller with a `RouteException`), and so does a class named in an attribute argument (a constant, an enum case or `new`; `X::class` is not checked) on a controller, its parents, a method or a routed action's parameter. A subclass needs its own `#[Attribute(...)]` and must be `readonly`, except a subclass of `InheritRoute`.

### Route Precedence and Unmatched Requests

Match order never depends on registration order: static paths first, catch-alls last, then dynamic paths by more static segments, then more constrained parameters, then longer static prefix, then registration order. A request that matches no route gets a 404, or a 405 with `Allow` when another method matches the path. It runs only the global middleware marked `#[RunsOnUnmatched]` (CORS), never session, CSRF or auth middleware.

### Route Parameters

Route parameters are defined in the path using curly braces: `/posts/{slug}`. `{id:\d+}` adds a regex constraint and `{path*}` is a catch-all for the final segment. Parameters are passed to the controller method.

### URL Generation

Named routes are turned into URLs through the injected `UrlGeneratorInterface` (and `route()` in Latte and Twig templates). There is no global helper. Absolute URLs use `routing.url` (`APP_URL`), never the request's `Host` header. Redirects to a named route go through `RedirectorInterface::toRoute()` (a `303` by default); `MessageResponderInterface` in `marko/session` adds a flash message, or a JSON `{"message": ...}` for a client that wants JSON.

### Modifying Route Behavior

To change what a route does without changing the route definition, use plugins on the controller method. The route stays the same; the behavior changes.

### Overriding Routes

To completely replace a vendor's controller, use `#[Preference]` on your controller class that extends the vendor's controller.

**Inheritance rules for routes when using Preference:**

| Scenario                                 | Result                           |
|------------------------------------------|----------------------------------|
| Method not overridden                    | Parent's route attribute applies |
| Method overridden with route attribute   | Your route attribute applies, and the parent action's `#[Middleware]`, route-attribute `middleware:` and `#[WithoutMiddleware]` are kept. Remove one with `#[WithoutMiddleware]` on the override |
| Method overridden with `#[InheritRoute]` | Parent's route (path, name, prefix) applies; class-level middleware and exclusions of the child and its ancestors, the parent action's method-level middleware and the override's own `#[Middleware]`/`#[WithoutMiddleware]` apply |
| Method overridden with `#[DisableRoute]` | Route is intentionally removed   |
| Method overridden with no attribute      | **ERROR** - ambiguous intent     |
| Parameter attribute (`ResolvesParameterInterface`) dropped on an override | **ERROR** - PHP does not inherit it; repeat it or use another one |

Method-level middleware is collected across the class hierarchy, like class-level middleware.

### Disabling Routes

To intentionally remove a route, override the method with the `#[DisableRoute]` attribute. This makes the intent explicit.

### Route Conflicts

If two modules define the same route path without one being a Preference of the other, the framework throws a loud error. Resolution options:

- Use Preference to make one extend the other
- Change one of the paths
- Disable one of the routes

### No Silent Override

Overriding a routed method without declaring intent (no route attribute, no DisableRoute) is an error. The framework requires explicit declaration.

---

## Configuration

### PHP Only

Configuration is always PHP. No XML. No YAML. No DSL. This provides:

- IDE autocompletion
- Type checking
- Easy refactoring
- Conditional logic when needed
- Actual syntax errors instead of silent failures

### Config Files Are the Single Source of Truth

All default values belong in config files, not hardcoded in application code. Getter methods throw `ConfigNotFoundException` when keys are missing - there are no silent fallbacks.

This provides:

- **Visibility** - All configurable options visible in one place
- **Override capability** - Higher-priority modules can override any value
- **Loud errors** - Missing config fails immediately with helpful messages
- **No hidden defaults** - Developers see exactly what values are used

```php
// CORRECT - config file defines defaults
// config/blog.php
return [
    'posts_per_page' => 10,
];

// CORRECT - no fallback, throws if missing
$perPage = $config->getInt('blog.posts_per_page');

// WRONG - hardcoded fallback hides missing config
$perPage = $config->getInt('blog.posts_per_page', 10);
```

### Module Configuration

Each module can have configuration files in its `config/` directory. These are PHP files that return arrays. Config merges in four steps, later winning: vendor module `config/`, then `modules/` module `config/`, then `app/` module `config/`, then the project-root `config/` (highest). Within a tier, modules merge in load order.

### Environment Variables

Environment variables should **only** be referenced in config files (`config/*.php`), never in application code. Config files act as the translation layer between environment and application.

```php
// CORRECT - env var in config file only
// config/database.php
use Marko\Config\Env;

return [
    'host' => Env::string('DB_HOST', 'localhost'),
    'port' => Env::int('DB_PORT', 3306, Range::between(1, 65535)),
];

// Application code reads config, not env vars
$host = $config->getString('database.host');

// WRONG - reading env vars in application code
$host = $_ENV['DB_HOST'] ?? 'localhost';
```

This centralizes environment handling and ensures all configurable values are documented in config files.

Read environment variables through `Marko\Config\Env` (`string`, `nullableString`, `int`, `nullableInt`, `float`, `bool`, `list`), never with casts or `filter_var()`. The global `env()` helper no longer exists (removed in 0.9.0), so calling it is a fatal `Call to undefined function env()`. `Env` throws `ConfigException` on a value it can't parse, naming the variable, so a typo fails the boot instead of becoming `0`, `false` or `true`. An unset or empty variable returns the default. `tests/ConfigEnvReadsTest.php` enforces this for every shipped `packages/*/config/*.php`.

### Typed Config Objects

A class marked `#[ConfigSection('name')]` is the typed object of one config section. Its constructor parameters are the keys (snake_case of the parameter name, or `#[ConfigKey('other.key')]`), typed `string`, `int`, `float`, `bool`, `array` (`#[ListOf('string')]` for a list), a backed enum, `Time\Duration` (seconds, or `#[ConfigKey(unit: DurationUnit::Minutes)]`) or a nested class with a nameless `#[ConfigSection]`. The container builds it through `Marko\Config\ConfigHydrator`, because `ConfigSection` implements core's `BuildsInstanceInterface`, and shares the result.

```php
#[ConfigSection('cors')]
readonly class CorsConfig
{
    public function __construct(
        #[ListOf('string')] public array $allowedOrigins,
        public int $maxAge,
    ) {}
}
```

- Every named section class in a module's `src/` is built and dropped at boot (`CheckConfigSectionsOnBoot`), so a missing key or wrong type stops the boot naming the key. A cached boot skips the check.
- A config class that only holds the settings of its own section is a section class with public properties. A class that has to work something out when asked keeps methods: a lookup by name (`MailConfig::driverConfig()`), another service (`CacheConfig::path()`), another package's section (`PageCacheConfig::bypassCookies()`), or a check that can only run on use (`TwoFactorConfig::issuer()`). A check for a value that is wrong on any machine sits in the constructor (`PaginationConfig`). An empty secret or a setting of an unused feature never stops a boot: the check stays where the value is used.
- The object is one value per key for the whole application: no scopes, no services as parameters.
- PHP does not inherit class attributes: a Preference for a section class repeats `#[ConfigSection]`, or gives the replacement a constructor of its own. Code reads the properties, so a getter the replacement overrides is not called.
- `arguments` and `make()` values for a class built by its attribute throw an `ArgumentException`.

### Scoped Configuration (Multi-tenant)

Configuration supports scoped access for multi-tenant applications. This is an **intentional exception** to the no-fallback rule.

When accessing config with a scope parameter, values cascade in this order:

1. `scopes.{tenant}` - Tenant-specific value (if exists)
2. `default` - Shared default value (if exists)
3. Direct access - Top-level config key

```php
// config/store.php
return [
    'default' => [
        'currency' => 'USD',
        'tax_rate' => 0.08,
    ],
    'scopes' => [
        'tenant-eu' => [
            'currency' => 'EUR',
            'tax_rate' => 0.19,
        ],
    ],
];

// Scoped access uses cascade
$config->getString('store.currency', 'tenant-eu');  // 'EUR' (from scopes.tenant-eu)
$config->getFloat('store.tax_rate', 'tenant-uk');   // 0.08 (falls back to default)

// Without scope - no cascade, accesses directly
$config->get('store.currency');                            // throws ConfigNotFoundException (not at top level)
$config->get('store.default.currency');                    // 'USD' (explicit path)
```

**Why this cascade is intentional:** Multi-tenant applications need tenants to inherit shared defaults while overriding specific values. Without cascade, every tenant config would need to duplicate all shared values. This is NOT a fallback for missing configuration - it's a feature for configuration inheritance.

---

## PHP Attributes

### Single Mechanism for Metadata

Marko uses PHP attributes as the single mechanism for decorating code with metadata. No XML. No config file alternatives. One way.

### Why Attributes

**Three clean separations:**
- Class name: What something IS
- Method name: What it DOES
- Attribute: WHERE it hooks or WHAT role it plays

**Additional benefits:**
- Tooling can discover everything via reflection
- Type safety and IDE support
- Colocation - metadata lives with the code it describes

### When to Use Attributes

Attributes are for metadata attached to code - things that describe what a class or method does within the framework:

- Plugins (`#[Plugin]`, `#[Before]`, `#[After]`)
- Observers (`#[Observer]`)
- Routes (`#[Get]`, `#[Post]`, etc.)
- Preferences (`#[Preference]`)
- Commands (`#[Command]`)
- Route disabling (`#[DisableRoute]`)
- Validation rules

### When NOT to Use Attributes

Attributes are wrong for system wiring and environment configuration:

- Module manifests (use `module.php`)
- Interface → implementation bindings (use module manifest)
- Environment-specific config (use config files + env vars)
- Feature flags (use config)
- Credentials and secrets (use environment variables)

### Framework Attributes Quick Reference

| Attribute                 | Target       | Purpose                                   |
|---------------------------|--------------|-------------------------------------------|
| `#[Plugin]`               | Class        | Marks class as a plugin for another class |
| `#[Before]`               | Method       | Plugin method runs before target          |
| `#[After]`                | Method       | Plugin method runs after target           |
| `#[Subject]`              | Parameter    | Plugin method receives the intercepted instance |
| `#[Observer]`             | Class        | Reacts to dispatched events               |
| `#[Preference]`           | Class        | Replaces another class globally           |
| `#[ConfigSection]`        | Class        | The class is built from a config section; the container shares it |
| `#[ConfigKey]`            | Parameter    | Names the key (and a Duration unit) of a config section parameter |
| `#[ListOf]`               | Parameter    | Entry type of an array parameter of a config section |
| `#[Get]`, `#[Post]`, etc. | Method       | Defines HTTP route                        |
| `#[Middleware]`           | Method/Class | Applies middleware; subclasses count      |
| `#[InheritRoute]`         | Method       | Keeps the parent's route on an overriding method; subclasses count |
| `#[DisableRoute]`         | Method       | Explicitly removes inherited route; subclasses count |
| `#[RoutePrefix]`          | Class        | Prefixes route paths and names (literal or from config); subclasses count |
| `#[WithoutMiddleware]`    | Method/Class | Skips global or route middleware; subclasses count |
| `#[RunsOnUnmatched]`      | Class        | Global middleware also runs on 404/405    |
| `#[CurrentUser]`          | Parameter    | Action receives the guard's user as its declared type |
| `#[BindEntity]`           | Parameter    | Action receives the entity a route parameter names; none is a 404 |
| `#[Command]`              | Class        | Registers CLI command                     |
| `#[DashboardWidget]`      | Class        | Adds a widget to the admin dashboard      |

### PHP Built-in Attributes to Use

| Attribute        | Purpose                        |
|------------------|--------------------------------|
| `#[\NoDiscard]`  | Warn if return value ignored   |
| `#[\Override]`   | Verify method overrides parent |
| `#[\Deprecated]` | Mark as deprecated             |

---

## CLI System

### Global `marko` Command

The CLI is installed globally via Composer and available everywhere:

```
composer global require marko/cli
```

Once installed, the `marko` command is available in any Marko project.

### Thin Client Architecture

The global `marko` command is intentionally minimal. It:

1. Finds the project root (looks for `vendor/marko/core`)
2. Loads the project's `vendor/autoload.php` and boots `Marko\Core\Application`
3. Hands off to the booted application to run the requested command

The global CLI has no functionality of its own. It never needs updating. All commands come from modules.

### Command Discovery

Modules register commands via the `#[Command]` attribute on command classes. The CLI discovers all commands at runtime by scanning loaded modules.

### Command Namespacing

Commands are namespaced by convention:

- `db:migrate` - database commands
- `route:list` - routing commands
- `module:list` - core module commands
- `cache:clear` - cache commands

### Built-in Commands

`marko/core` provides basic commands:
- `module:list` - Show all modules and their status
- `list` - Show all available commands
- `plugin:list` - Show the plugins on each method, in run order
- `discovery:cache`, `discovery:clear` - Compile and remove the discovery cache

Other modules provide their own:
- `marko/routing`: `route:list`, `routing:signing-key`
- `marko/encryption`: `encryption:key`
- `marko/database`: `db:migrate`, `db:rollback`, `db:seed`
- `marko/cache`: `cache:clear`

---

## Error Handling

### Fail Loud Philosophy

Every error provides:
- Clear description of what went wrong
- Context about where it happened
- Suggestion for how to fix it

### Error Handler Interface

Error handling is provided by a module that binds `ErrorHandlerInterface`. This follows the standard interface/implementation split:

- `marko/errors` - Defines interfaces
- `marko/errors-simple` - Minimal error pages, production-appropriate. It declares `SimpleErrorHandler` as a fallback and registers whichever handler is in effect at boot
- `marko/errors-advanced` - Pretty stack traces, suggestions, development-friendly. It binds `AdvancedErrorHandler`, which replaces the fallback

### Common Error Types

| Error                         | Cause                                | Resolution                                    |
|-------------------------------|--------------------------------------|-----------------------------------------------|
| `BindingException`            | No implementation for interface      | Install appropriate driver package            |
| `BindingConflictException`    | Multiple bindings, or multiple fallbacks with no binding, for same interface | Bind it in a higher-priority module or remove one |
| `PreferenceConflictException` | Two Preferences for one class, a Preference on an interface, or one that replaces a missing class | Move or remove one; bind interfaces under `bindings` |
| `ModuleException`             | Module manifest issues               | Check syntax and dependencies                 |
| `CircularDependencyException` | Modules depend on each other         | Refactor module boundaries                    |
| `RouteConflictException`      | Duplicate route definitions          | Use Preference or change paths                |
| `RouteException`              | Override without attribute           | Add route attribute or DisableRoute           |
| `PluginException`             | Plugin configuration issues          | Check target class and method exist           |

---

## Bootstrap Process

### Entry Point

Every Marko application starts with `Marko\Core\Application::boot($basePath)`. `vendor/marko/core/bootstrap.php` is a legacy entry point that does the same from three explicit paths.

### marko/core Special Status

`marko/core` is both a module (has `composer.json`) and the bootstrap (has `Application`). It's the only package with this dual role because it's the foundation that loads everything else.

### Boot Sequence

1. **Autoload**: Composer autoloader is loaded
2. **Bootstrap**: `Application::boot()` is called
3. **Scan**: Module loader scans `vendor/`, `modules/`, and `app/` for `composer.json` files
4. **Parse**: All module manifests are read
5. **Validate**: Dependencies are checked, conflicts detected
6. **Sort**: Topological sort determines load order
7. **Boot**: Bindings, then fallbacks, Preferences, plugins, observers, commands and routes are registered, then the modules' `boot` callbacks run in load order
8. **Ready**: Container is ready, application can handle requests

Outside development, `marko discovery:cache` compiles steps 3-6 plus attribute, route, global middleware and entity discovery into `storage/cache/discovery.php`. A boot from that cache scans nothing: it requires each cached module's `module.php` (closures stay live) and hydrates everything else. Packages add their own sections through `DiscoveryCacheContributorInterface` (declared under `discovery` in `module.php`). A fingerprint of `vendor/composer/installed.json` and the `modules/`/`app/` module directories makes a stale cache fail loudly; it is never rebuilt silently. So does a `module.php` that now disables its cached module, or whose `sequence`, `globalMiddleware`, `plugins`, `disabledPlugins`, or `enabledPlugins` changed since the compile.

In every environment, `ParsedFiles` records what each tokenization found, so a file is parsed once per boot however many `ClassFileParser` instances ask; `Application::initialize()` clears the record at the start of every boot, and a lookup misses when the file's modified time or size changed. In development only, `DevelopmentClassNames` carries the class names between requests in `storage/cache/discovery-development.json` (path, modified time, size, and class names): it seeds `ParsedFiles` with unchanged files at boot and is saved atomically after a successful boot when something changed. It is JSON and never included as PHP. A corrupt or unwritable store is reported with `error_log()` and discovery parses live. Classes are still loaded and reflected on every request. `marko discovery:clear` removes the store, and production neither reads nor writes it.

In every environment, `DiscoveryScope` is open while `Application::initialize()` runs, so `ClassFileParser` walks each directory once and reads each file once, shared by all scanners and parser instances, and a shared source is served only while the file's modified time and size still match. The scope closes when boot ends, also when the boot throws, which releases the listings and sources, so nothing is shared outside a boot and there is nothing to clear.

In development only, `VendorAttributeFiles` (a static record) holds, for each directory of a Composer-installed vendor package, the PHP files that can carry an attribute, in walk order: a file containing `#[`, a file whose class has an attributed method, property, or constant (own or inherited), and a file skipped for a missing suggested package. On later boots, attribute scanners do not walk, read, or load the unlisted files, and a hand edit that gives one its first attribute needs `marko discovery:clear`. A directory is covered only when both its given path and its real path are under `vendor/`, so `app/`, `modules/`, and symlinked path packages are always scanned live. `DevelopmentVendorFiles` (which shares `AbstractDevelopmentStore` with `DevelopmentClassNames`) loads the lists from `storage/cache/discovery-development-vendor.json` before any scanner runs and saves them after a successful boot when something changed. Both store files hold the paths of files inside the project root relative to it, and the paths of files outside it as absolute. They are keyed to the hash and modified time of `vendor/composer/installed.json`; without that file everything is scanned live. The record is cleared at the start of boot, in `shutdown()`, and in `DiscoveryCompiler::compile()`, so `discovery:cache` compiles from a full live scan. `marko discovery:clear` removes both stores, and production neither reads nor writes them. **Scanner rule:** a scanner that selects classes through an attribute on a class or a member uses `ClassFileParser::findPhpFilesWithAttributes()`; one that selects by interface or in any other way uses `findPhpFiles()`, which always returns every PHP file.

### Web Entry Point

```
public/index.php
  → vendor/autoload.php
  → Application::boot()
  → Application::handleRequest()
```

### CLI Entry Point

```
marko command:name
  → Find project root
  → vendor/autoload.php
  → Application::initialize()
  → Run command
```

---

## Development & Release Process

### Repository Structure

Marko is developed as a monorepo hosted at `github.com/marko-php/marko`. All packages live in a single repository for easier maintenance, coordinated changes, and simplified contribution.

```
marko/
  packages/
    core/
    routing/
    database/
    database-mysql/
    database-pgsql/
    cache/
    cache-file/
    cache-redis/
    view/
    view-latte/
    cli/
    errors/
    errors-advanced/
  composer.json
  README.md
  LICENSE
```

Each package under `packages/` has its own `composer.json` and can be installed independently via Composer.

### Split Repositories

For Composer/Packagist compatibility, each package is automatically split to its own read-only repository:

- `github.com/marko-php/marko-core` (read-only mirror)
- `github.com/marko-php/marko-routing` (read-only mirror)
- `github.com/marko-php/marko-database` (read-only mirror)
- etc.

These split repos are automatically synced via GitHub Actions. Contributors never commit to them directly - all development happens in the main monorepo.

### Unified Versioning

All Marko packages share the same version number. When a release is tagged, every package gets that tag, even if only one package changed.

**Why unified versioning:**

| Benefit              | Explanation                                   |
|----------------------|-----------------------------------------------|
| Clear compatibility  | All v1.2.3 packages work together, guaranteed |
| Simple upgrades      | Upgrade everything to same version, no matrix |
| One changelog        | All changes documented in one place           |
| No version confusion | No "which routing works with which core?"     |

**Example:**

A bug fix in `marko/database` triggers release v1.2.4. All packages become v1.2.4:

- `marko/core: 1.2.4` (no changes, just new tag)
- `marko/routing: 1.2.4` (no changes, just new tag)
- `marko/database: 1.2.4` (contains the fix)

Users see `1.2.4` and know everything is compatible. Packages without changes simply have identical code to the previous version.

### Semantic Versioning

Marko follows semantic versioning (SemVer) from 1.0.0 on. Until then, a minor release may contain breaking changes (see `.claude/release-process.md`):

- **Patch** (1.2.3 → 1.2.4): Bug fixes, no breaking changes
- **Minor** (1.2.4 → 1.3.0): New features, backward compatible
- **Major** (1.3.0 → 2.0.0): Breaking changes

### Release Workflow

Releases are managed through the monorepo with automated tooling:

1. **Development**: All work happens in the monorepo via pull requests
2. **Release**: Maintainer runs release command with desired version
3. **Automation**: Tooling runs the full test suite, writes the changelog, tags the release, pushes
4. **Split**: GitHub Action splits each package to its read-only repo with the same tag
5. **Packagist**: Packagist picks up new tags from split repos automatically

### Interdependencies

Packages that depend on each other use `self.version`:

```json
{
    "require": {
        "marko/core": "self.version"
    }
}
```

It resolves to the tag's own version, so every package of a release requires exactly that release. This ensures packages stay in sync.

### Official Resources

| Resource            | Location                     |
|---------------------|------------------------------|
| Website             | marko.build                  |
| GitHub Organization | github.com/marko-php         |
| Monorepo            | github.com/marko-php/marko    |
| Packagist           | packagist.org/packages/marko |

---

## Summary

### One Way, The Right Way

- Attributes for code metadata
- Config files for system wiring
- Modules for everything
- Loud errors for everything else

### Explicit Over Implicit

- Explicit dependencies via constructor injection
- Explicit overrides via Preferences
- Explicit configuration via PHP files
- No silent failures
- No traits (use composition instead)
- No magic methods

### True Modularity

- Everything is a module
- Interface/implementation split
- Clean package boundaries
- Composer-native naming
- Three directories with clear purpose

### Developer Protection

- Constraints that create quality
- Guardrails that guide, not wall
- Every "no" has a "yes, this way instead"

**Marko: The modular PHP framework. Pragmatically opinionated.**

