---
title: Installation
description: Install Marko and create your first project.
---

Get Marko installed and running in under a minute. This guide covers requirements, project creation, and choosing the right package set for your use case.

## Requirements

- **PHP 8.6.0+** with the following extensions:
  - `mbstring`
  - `fileinfo`
  - `openssl`, for `marko/encryption-openssl`
  - `pdo` and the driver for your database, for a `marko/database-*` package
- **Composer 2.x**

Some packages need more, such as `pcntl` for queue workers. See [Going to Production](/docs/guides/production/#requirements).

Marko requires PHP 8.6.0 or later. The `^8.6.0` constraint also allows newer 8.x releases.

## Create a New Project

```bash
composer create-project marko/skeleton my-app
cd my-app
cp .env.example .env
```

The `.env` file sets `APP_ENV=local`. Without it, Marko runs as if in production: error pages hide their details, and `marko db:migrate` does not generate migrations.

The file also lists `ENCRYPTION_KEY` and `URL_SIGNING_KEY`, both empty. A new app runs without them. Set `ENCRYPTION_KEY` with `marko encryption:key --write` when you use the file or Redis cache, a queue or encrypted columns, and `URL_SIGNING_KEY` with `marko routing:signing-key --write` when you use signed URLs, such as email verification links. See [Generating a Key](/docs/packages/encryption/#generating-a-key) and [The signing key](/docs/packages/routing/#the-signing-key).

## Choose Your Stack

Marko's `marko/framework` metapackage bundles the most common packages. You can also install only what you need:

### Full Web Application

```bash
composer require marko/framework
```

Includes core, routing, CLI, error handling, configuration, hashing, and validation. Add database, caching, sessions, and other packages as needed.

### Minimal API

```bash
composer require marko/core marko/routing marko/config marko/env
```

Just the essentials for a lightweight JSON API.

### Headless / CLI

```bash
composer require marko/core marko/cli marko/config marko/env
```

For command-line tools and background workers without HTTP overhead.

## Directory Structure

After installation, your project looks like this:

```
my-app/
├── app/                  # Your application modules (highest priority)
├── modules/              # Third-party modules (medium priority)
├── vendor/               # Composer packages (lowest priority)
├── public/
│   └── index.php         # Web entry point
├── config/               # Application configuration
├── storage/              # Logs, cache, sessions
├── composer.json
└── .env.example
```

## Install the CLI

Install the `marko` command globally so you can run it from anywhere:

```bash
composer global require marko/cli
```

Make sure Composer's global bin directory is in your `PATH`. Add this to your shell profile (`~/.bashrc`, `~/.zshrc`, etc.) if it isn't already:

```bash
export PATH="$(composer global config bin-dir --absolute --quiet):$PATH"
```

Verify it works:

```bash
marko list
```

This shows all available commands. Each package registers its own commands — for example, installing `marko/database` adds `db:migrate`, `db:seed`, and other database commands. The more packages you install, the more commands become available.

> You can also run commands locally with `./vendor/bin/marko` if you prefer not to install globally.

## Next Steps

- [Build your first application](/docs/getting-started/first-application/)
- [Understand the project structure](/docs/getting-started/project-structure/)
- [Configure your application](/docs/getting-started/configuration/)
