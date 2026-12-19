```
██      ██   ██████   ██████    ██   ██   ██████
████  ████  ██    ██  ██   ██   ██  ██   ██    ██
██ ████ ██  ████████  ██████    █████    ██    ██
██  ██  ██  ██    ██  ██   ██   ██  ██   ██    ██
██      ██  ██    ██  ██    ██  ██   ██   ██████
```

**The Modular PHP Framework.** Nothing is final.

In Marko, everything is a module: your code, the modules you buy or install, and the framework itself. Any module can be changed from another module, without touching the original code.

[Documentation](https://marko.build/docs/) · [Watch the intro](https://shu.st/IdMa1L) · [Get started](https://marko.build/docs/getting-started/introduction/) · [Why Marko?](#why-marko) · [Packages](#packages)

[![PHP 8.6.0+](https://img.shields.io/badge/PHP-8.6.0%2B-7A86B8?style=flat-square)](https://www.php.net/releases/8.6/en.php)
[![License: MIT](https://img.shields.io/badge/License-MIT-E8B931?style=flat-square)](LICENSE)
[![Active Development](https://img.shields.io/badge/Status-Active%20Development-00C853?style=flat-square)](#status)
[![Latest Version](https://img.shields.io/packagist/v/marko/core?style=flat-square)](https://packagist.org/packages/marko/core)
[![Total Downloads](https://img.shields.io/packagist/dt/marko/core?style=flat-square)](https://packagist.org/packages/marko/core)

---

## Why Marko?

Some applications are never finished by one team. A store adds a payment module, a shipping module, and a theme from three different vendors, then a developer has to make them behave as one. That is the world of Magento, Drupal, and WordPress: platforms built on modules that other people wrote.

Marko is a framework for building applications like that, without the kitchen sink: you install only the parts you need.

### "Can't I do that with Symfony components?"

Components and modules solve different problems.

A **component** is a library. Your code calls it. Symfony's are excellent, but a pile of components doesn't say how one finished feature changes another.

A **module** is a finished feature: its routes, entities, templates, config, and commands in one folder. And in Marko, every module can be changed from the outside by any other.

Say you buy a third-party module, and your client needs one step to work differently:

| | What you do |
|---|---|
| **Most frameworks** | Look for a hook, an event, a setting, or a service you can swap. If the author didn't leave one in the right place, fork the package and maintain it yourself |
| **Marko** | Write a small module that changes that one method. The third-party module stays as it is, and you can still update it |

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

### Opinionated, with sharp knives

Marko has opinions, and the docs always show the recommended way. Nothing is locked, though: every class can be replaced and every method changed, so when your project needs something else, you can do it.

### No magic

No facades, no magic methods, no hidden conventions. Dependencies are in the constructor and every class can be opened and read. And when a plugin does change a class, you can see it: Marko's editor support shows the plugins and observers of a class right above it. You never have to guess what happens or where.

### Errors that tell you the fix

Marko doesn't stop at what went wrong. Misspell a method in the plugin above and you get this:

```
Error: Plugin 'App\Shout\Plugin\ShoutPlugin' hooks
       'App\Hello\Controller\HelloController::indx()' with #[After] on
       'App\Shout\Plugin\ShoutPlugin::indx()', but
       'App\Hello\Controller\HelloController' has no method indx()
  Context: While registering plugin 'App\Shout\Plugin\ShoutPlugin'
           targeting 'App\Hello\Controller\HelloController'
  Suggestion: Did you mean index()? Rename the plugin method,
              or use #[After(method: 'index')]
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
| **Laravel** | Clean APIs and a fast start | Dependencies you can see instead of facades, and packages you can change from the outside |
| **Drupal** | A site assembled from modules | Plain PHP instead of YAML files, and no hook names to learn |
| **WordPress** | Features you add by dropping in a folder | Change any class, not only the places that offer a hook |

In one line: **Magento's extensibility, with Laravel's developer experience.** There are guides for [Magento](https://marko.build/docs/guides/coming-from-magento/) and [Laravel](https://marko.build/docs/guides/coming-from-laravel/) developers.

## Packages

Marko has packages for databases, caching, queues, mail, authentication, real-time updates, search, an admin panel, testing, and more. Most come as an interface with several drivers; for example, you can start with files and move to Redis later without changing your code.

[Browse all packages](https://marko.build/docs/packages/)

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

Created by [Mark Shust](https://markshust.com).

## License

Marko is open-source software licensed under the [MIT License](LICENSE).
