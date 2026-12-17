---
title: marko/skeleton
description: The official application template for starting new Marko Framework projects.
---

The official application template for starting new Marko Framework projects. This is a `composer create-project` template that scaffolds a ready-to-use project structure with the entry point, directory layout, environment config, and dev tooling pre-configured.

## Installation

```bash
composer create-project marko/skeleton my-app
cd my-app
```

## Project Structure

```
my-app/
├── app/                # Your application modules
│   └── hello/          # Starter module: answers GET / (edit or delete it)
│       ├── composer.json
│       └── src/Controller/HelloController.php
├── config/             # Root configuration overrides
├── modules/            # Third-party modules
├── public/
│   └── index.php       # Web entry point
├── storage/            # Logs, cache, sessions
├── tests/
│   └── Pest.php        # Pest bootstrap: binds Marko\Testing\TestCase
├── .env.example        # Environment variable template
├── composer.json
└── phpunit.xml         # Test suites: app/, modules/ and tests/; sets APP_ENV=testing
```

## Entry Point

The `public/index.php` bootstraps the application:

```php
<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Marko\Core\Application;

$app = Application::boot(dirname(__DIR__));
$app->handleRequest();
```

`Application::boot()` discovers modules, registers bindings, and builds the DI container. `handleRequest()` routes the incoming HTTP request to the matched controller.

## Getting Started

1. Copy the environment template:

```bash
cp .env.example .env
```

2. Start the dev server:

```bash
marko up
```

The global `marko` command comes from [`marko/cli`](/docs/packages/cli/#installation). Without it, run `vendor/bin/marko up`.

3. Visit [http://localhost:8000](http://localhost:8000). The page shows `Hello from Marko!`. It comes from the starter module at `app/hello/src/Controller/HelloController.php`. Edit the response in that file to change the page. Delete the `app/hello` folder when you no longer want it (`app/.gitkeep` keeps `app/` in place).

The starter answers `GET /`. If you add a module that also routes `/`, delete the starter first: two modules with the same route stop the app at boot.

## Included Dependencies

| Package | Description |
|---|---|
| [`marko/framework`](/docs/packages/framework/) | Metapackage bundling core, routing, CLI, errors, config, hashing, validation |
| [`marko/env`](/docs/packages/env/) | Environment variable loading (read in config files with [`Env`](/docs/packages/config/#environment-variables)) |
| [`marko/log`](/docs/packages/log/) | `LoggerInterface` and the shared logger (also required by [`marko/queue`](/docs/packages/queue/)) |
| [`marko/log-file`](/docs/packages/log-file/) | `file` log handler: writes rotated files to `storage/logs` |
| [`marko/log-stream`](/docs/packages/log-stream/) | `stream` log handler: writes to stderr, for containers and PaaS |

### Dev Dependencies

| Package | Description |
|---|---|
| [`marko/devserver`](/docs/packages/devserver/) | `marko up` / `marko down` development environment |
| [`marko/testing`](/docs/packages/testing/) | Fakes, HTTP test client and Pest expectations |
| `pestphp/pest` | Testing framework |

## Environment Configuration

The `.env.example` ships with:

```env
APP_ENV=local
APP_DEBUG=true
APP_URL=http://localhost:8000

# Needed by the cache drivers that store data outside the process, by queues
# and by encrypted columns. Base64 key for the cipher.
# Generate with: marko encryption:key --write
ENCRYPTION_KEY=

# Signed URLs (marko/routing). At least 32 bytes; do not reuse ENCRYPTION_KEY.
# Generate with: marko routing:signing-key --write
URL_SIGNING_KEY=

# Logging (marko/log). Both handlers ship: file writes to storage/logs (rotated),
# stream writes to stderr. Containers and PaaS use stream (the platform collects
# stderr); file,stream writes to both.
LOG_HANDLERS=file
# Unexpected exceptions thrown while a request is handled are logged by default.
# LOG_UNHANDLED_EXCEPTIONS=false
```

The two keys are empty on purpose. Generate them per environment, when you need them:

- `marko encryption:key --write` sets `ENCRYPTION_KEY`, which the file and Redis cache drivers, the queue and encrypted columns need (see [Generating a Key](/docs/packages/encryption/#generating-a-key)).
- `marko routing:signing-key --write` sets `URL_SIGNING_KEY`, which [signed URLs](/docs/packages/routing/#signed-urls) need. Signing with an empty key throws `UrlSigningException`.

`LOG_HANDLERS=file` suits local development: records go to `storage/logs`. Both handler packages are installed, so switching is a configuration change, not a `composer require` --- see [Logging in Production](/docs/guides/logging/#logging-in-production).

See the [Configuration guide](/docs/getting-started/configuration/) for adding database, cache, and other environment variables.

## Next Steps

- [Your First Application](/docs/getting-started/first-application/) — Add your own module, route and controller next to the starter
- [Project Structure](/docs/getting-started/project-structure/) — Understand the directory layout in depth
- [Create a Custom Module](/docs/tutorials/custom-module/) — Build a reusable module inside `app/`
- [marko/framework](/docs/packages/framework/) — See all optional packages you can add

## Requirements

- PHP 8.6.0 or higher
