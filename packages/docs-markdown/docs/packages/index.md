---
title: All Packages
description: Every Marko package, grouped by what it does.
sidebar:
  label: All Packages
  order: 0
---

Marko ships as separate packages, so you install only what you need. Packages with interchangeable backends split the interface from its drivers: your code uses the interface, and the driver you install does the work.

To install one, run `composer require marko/<name>`.

## Core

| Package | Description |
|---------|-------------|
| [core](/docs/packages/core/) | DI container, module discovery, bootstrap, plugin & preference systems |
| [config](/docs/packages/config/) | PHP-native configuration with dot-notation access |
| [env](/docs/packages/env/) | Environment variable loading |
| [routing](/docs/packages/routing/) | Attribute-based HTTP routing with conflict detection |
| [roadrunner](/docs/packages/roadrunner/) | RoadRunner application server driver |
| [cli](/docs/packages/cli/) | Console command system with attribute-driven discovery |
| [framework](/docs/packages/framework/) | Full-stack metapackage for rapid setup |

## Database

| Package | Description |
|---------|-------------|
| [database](/docs/packages/database/) | Database abstraction, migrations, entity management |
| [database-pgsql](/docs/packages/database-pgsql/) | PostgreSQL driver |
| [database-mysql](/docs/packages/database-mysql/) | MySQL driver |
| [database-sqlite](/docs/packages/database-sqlite/) | SQLite driver |
| [database-readwrite](/docs/packages/database-readwrite/) | Read/write connection splitting |

## Caching

| Package | Description |
|---------|-------------|
| [cache](/docs/packages/cache/) | Cache contracts and manager |
| [cache-array](/docs/packages/cache-array/) | In-memory cache (testing) |
| [cache-file](/docs/packages/cache-file/) | Filesystem cache driver |
| [cache-redis](/docs/packages/cache-redis/) | Redis cache driver |

## Full-Page Caching

| Package | Description |
|---------|-------------|
| [page-cache](/docs/packages/page-cache/) | Full-page HTTP cache contracts and middleware |
| [page-cache-file](/docs/packages/page-cache-file/) | File-based page cache driver |
| [page-cache-entity](/docs/packages/page-cache-entity/) | Auto-purge page cache tags on entity save/delete |

## Session

| Package | Description |
|---------|-------------|
| [session](/docs/packages/session/) | Session contracts and manager |
| [session-file](/docs/packages/session-file/) | File-based sessions |
| [session-database](/docs/packages/session-database/) | Database-backed sessions |

## Mail

| Package | Description |
|---------|-------------|
| [mail](/docs/packages/mail/) | Mail contracts and manager |
| [mail-log](/docs/packages/mail-log/) | Log driver (development) |
| [mail-smtp](/docs/packages/mail-smtp/) | SMTP driver |

## Queue

| Package | Description |
|---------|-------------|
| [queue](/docs/packages/queue/) | Queue contracts and manager |
| [queue-sync](/docs/packages/queue-sync/) | Synchronous driver (development) |
| [queue-database](/docs/packages/queue-database/) | Database-backed queue |
| [queue-rabbitmq](/docs/packages/queue-rabbitmq/) | RabbitMQ driver |
| [queue-redis](/docs/packages/queue-redis/) | Redis driver |

## Logging

| Package | Description |
|---------|-------------|
| [log](/docs/packages/log/) | Logging contracts, shared logger, and formatters |
| [log-file](/docs/packages/log-file/) | File-based log driver |
| [log-stream](/docs/packages/log-stream/) | Stream log driver (stdout/stderr) |

## Views, Templates & Layout

| Package | Description |
|---------|-------------|
| [view](/docs/packages/view/) | View contracts and template resolution |
| [view-latte](/docs/packages/view-latte/) | Latte template engine integration |
| [view-twig](/docs/packages/view-twig/) | Twig template engine integration |
| [layout](/docs/packages/layout/) | Attribute-driven layout system with slot-based component composition |
| [forms](/docs/packages/forms/) | Redirect back with flashed validation errors and old input, plus form template helpers |

## Error Handling

| Package | Description |
|---------|-------------|
| [errors](/docs/packages/errors/) | Error handling contracts |
| [errors-simple](/docs/packages/errors-simple/) | Minimal error handler |
| [errors-advanced](/docs/packages/errors-advanced/) | Rich error pages with stack traces |

## HTTP

| Package | Description |
|---------|-------------|
| [http](/docs/packages/http/) | HTTP client contracts |
| [http-guzzle](/docs/packages/http-guzzle/) | Guzzle HTTP driver |

## Filesystem

| Package | Description |
|---------|-------------|
| [filesystem](/docs/packages/filesystem/) | Filesystem contracts |
| [filesystem-local](/docs/packages/filesystem-local/) | Local filesystem driver |
| [filesystem-s3](/docs/packages/filesystem-s3/) | Amazon S3 driver |

## Encryption

| Package | Description |
|---------|-------------|
| [encryption](/docs/packages/encryption/) | Encryption contracts |
| [encryption-openssl](/docs/packages/encryption-openssl/) | OpenSSL driver |

## Media

| Package | Description |
|---------|-------------|
| [media](/docs/packages/media/) | Image processing contracts |
| [media-gd](/docs/packages/media-gd/) | GD driver |
| [media-imagick](/docs/packages/media-imagick/) | ImageMagick driver |

## Pub/Sub & Real-Time

| Package | Description |
|---------|-------------|
| [broadcasting](/docs/packages/broadcasting/) | Realtime broadcasting contracts and channel authorization |
| [broadcasting-amphp](/docs/packages/broadcasting-amphp/) | Self-hosted async SSE broadcasting server on amphp |
| [broadcasting-mercure](/docs/packages/broadcasting-mercure/) | Mercure hub broadcasting driver |
| [broadcasting-pusher](/docs/packages/broadcasting-pusher/) | Pusher-protocol broadcasting driver (Pusher, Soketi, Reverb) |
| [pubsub](/docs/packages/pubsub/) | Pub/Sub contracts |
| [pubsub-pgsql](/docs/packages/pubsub-pgsql/) | PostgreSQL LISTEN/NOTIFY driver |
| [pubsub-redis](/docs/packages/pubsub-redis/) | Redis Pub/Sub driver |
| [sse](/docs/packages/sse/) | Server-Sent Events |
| [amphp](/docs/packages/amphp/) | Async foundation with AMPHP |

## Security & Access Control

| Package | Description |
|---------|-------------|
| [authentication](/docs/packages/authentication/) | Guard-based authentication |
| [authentication-database](/docs/packages/authentication-database/) | Database-backed password reset tokens and per-device remember-me tokens |
| [authentication-passkey](/docs/packages/authentication-passkey/) | Passkey (WebAuthn) sign-in and management |
| [authentication-token](/docs/packages/authentication-token/) | Token/API authentication |
| [authentication-two-factor](/docs/packages/authentication-two-factor/) | Two-factor authentication (TOTP + recovery codes) |
| [authorization](/docs/packages/authorization/) | Policy-based authorization |
| [hashing](/docs/packages/hashing/) | Password hashing |
| [security](/docs/packages/security/) | Security utilities and middleware |
| [cors](/docs/packages/cors/) | Cross-Origin Resource Sharing |
| [ratelimiter](/docs/packages/ratelimiter/) | Request rate limiting |

## Admin

| Package | Description |
|---------|-------------|
| [admin](/docs/packages/admin/) | Admin panel foundation |
| [admin-auth](/docs/packages/admin-auth/) | Admin authentication |
| [admin-api](/docs/packages/admin-api/) | Admin REST API |
| [admin-panel](/docs/packages/admin-panel/) | Admin UI panel |
| [admin-panel-latte](/docs/packages/admin-panel-latte/) | Latte templates for admin panel |
| [admin-panel-twig](/docs/packages/admin-panel-twig/) | Twig templates for admin panel |

## Utilities

| Package | Description |
|---------|-------------|
| [api](/docs/packages/api/) | REST API foundation |
| [clock](/docs/packages/clock/) | PSR-20 system clock |
| [process](/docs/packages/process/) | Run external commands and capture their output |
| [redis](/docs/packages/redis/) | Shared Redis connections |
| [validation](/docs/packages/validation/) | Input validation |
| [validation-database](/docs/packages/validation-database/) | Entity-backed Exists and Unique rules |
| [pagination](/docs/packages/pagination/) | Query result pagination |
| [notification](/docs/packages/notification/) | Notification contracts |
| [notification-database](/docs/packages/notification-database/) | Database notification driver |
| [translation](/docs/packages/translation/) | Translation contracts |
| [translation-file](/docs/packages/translation-file/) | File-based translations |
| [search](/docs/packages/search/) | Search abstraction |
| [scheduler](/docs/packages/scheduler/) | Task scheduling |
| [health](/docs/packages/health/) | Health check endpoints |
| [webhook](/docs/packages/webhook/) | Webhook handling |
| [devserver](/docs/packages/devserver/) | Local development server |
| [debugbar](/docs/packages/debugbar/) | Development debugbar and request profiler |

## Frontend & Build

| Package | Description |
|---------|-------------|
| [vite](/docs/packages/vite/) | Vite integration — asset manifest resolution, dev-server detection, and template functions |
| [inertia](/docs/packages/inertia/) | Inertia.js protocol — middleware, response factory, shared data, SSR |
| [inertia-react](/docs/packages/inertia-react/) | React frontend marker binding for Inertia |
| [inertia-svelte](/docs/packages/inertia-svelte/) | Svelte frontend marker binding for Inertia |
| [inertia-vue](/docs/packages/inertia-vue/) | Vue 3 frontend marker binding for Inertia |

## Documentation

| Package | Description |
|---------|-------------|
| [docs](/docs/packages/docs/) | Documentation search contracts |
| [docs-markdown](/docs/packages/docs-markdown/) | Canonical Marko documentation content |
| [docs-fts](/docs/packages/docs-fts/) | FTS5 lexical search driver for documentation |

## AI-Assisted Development

| Package | Description |
|---------|-------------|
| [devai](/docs/packages/devai/) | AI tooling installer/orchestrator — wires MCP, LSP, and per-agent configs |
| [mcp](/docs/packages/mcp/) | Model Context Protocol server exposing Marko codebase introspection |
| [lsp](/docs/packages/lsp/) | Language Server Protocol implementation for Marko semantics |
| [codeindexer](/docs/packages/codeindexer/) | Shared static-analysis library backing the AI tooling |
| [claude-plugins](/docs/ai-assisted-development/) | Claude Code marketplace manifest and plugin assets |

## Testing

| Package | Description |
|---------|-------------|
| [testing](/docs/packages/testing/) | Test fakes, assertions, and Pest expectations |
