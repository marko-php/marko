```
██      ██   ██████   ██████    ██   ██   ██████
████  ████  ██    ██  ██   ██   ██  ██   ██    ██
██ ████ ██  ████████  ██████    █████    ██    ██
██  ██  ██  ██    ██  ██   ██   ██  ██   ██    ██
██      ██  ██    ██  ██    ██  ██   ██   ██████
```

**The modular PHP framework.** Pragmatically opinionated.

Build an application out of modules, and change any part of any module from your own code: yours, one you installed, or the framework's own.

[Watch the intro](https://shu.st/IdMa1L) · [Documentation](https://marko.build/docs/) · [Get started](https://marko.build/docs/getting-started/introduction/) · [Packages](https://marko.build/docs/packages/)

[![PHP 8.6.0+](https://img.shields.io/badge/PHP-8.6.0%2B-7A86B8?style=flat-square)](https://www.php.net/releases/8.6/en.php)
[![License: MIT](https://img.shields.io/badge/License-MIT-E8B931?style=flat-square)](LICENSE)
[![Active Development](https://img.shields.io/badge/Status-Active%20Development-00C853?style=flat-square)](#status)
[![Latest Version](https://img.shields.io/packagist/v/marko/core?style=flat-square)](https://packagist.org/packages/marko/core)
[![Total Downloads](https://img.shields.io/packagist/dt/marko/core?style=flat-square)](https://packagist.org/packages/marko/core)

## Why Marko

**Simple.** Code is written by agents now, and read by people. Marko is plain PHP with one way to do each job: no XML, no YAML, and nothing hidden. Agents get it right, and you can read every line they wrote.

**Extensible.** Build for your own use case, and change any part of the system from a module of your own. There's no proprietary language to learn and no hosted platform deciding what you're allowed to change. It runs on your server, and the code is yours.

**Maintained.** One major release a year from 1.0, so there's little to relearn. Security fixes ship on their own as soon as they're ready. Upgrades are guided by Marko's own tooling, including major versions.

[![Introducing Marko](https://img.youtube.com/vi/P_1TtSBQ2vo/maxresdefault.jpg)](https://shu.st/IdMa1L)

## Simple: your first route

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

Open [http://localhost:8000](http://localhost:8000). You're looking at your first module, `app/hello`. Its one class is `src/Controller/HelloController.php`:

```php
<?php

declare(strict_types=1);

namespace App\Hello\Controller;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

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

Your editor and your coding agent see the project the same way you do:

```bash
composer require --dev marko/devai
marko devai:install
```

That adds a language server for your editor, and a project index that agents can query for your modules, routes, plugins and observers. [Read more](https://marko.build/docs/ai-assisted-development/).

## Extensible: change it without editing it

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

It works the same when the first module is one you bought or installed, or part of Marko. The author doesn't have to plan for it, and there's no list of approved extension points.

| Tool | What it does |
|---|---|
| **Plugin** | Changes the input or output of a public method |
| **Preference** | Replaces a whole class with yours, everywhere |
| **Observer** | Reacts when something happens |

Modules load from `vendor/`, then `modules/`, then `app/`, and later ones win. **Your code always has the last word,** and an update never overwrites it.

Misspell a method in that plugin, and Marko tells you the fix:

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

Nothing fails silently.

Next: [build your first application](https://marko.build/docs/getting-started/first-application/).

## Maintained: a schedule you can plan around

| | |
|---|---|
| **Releases** | One major version a year, starting with 1.0 |
| **Security fixes** | Released on their own as soon as they're ready, for the current major version and the one before it |
| **Breaking changes** | Every change is checked against the public API before it merges |
| **Dependencies** | Checked for security advisories every night |
| **Upgrades** | Tell your agent to upgrade. It reads the release notes, checks your code, makes the changes on a new branch, and reports what it did. [How it works](https://marko.build/docs/ai-assisted-development/upgrading/) |
| **Reporting a problem** | Privately, through the [security policy](SECURITY.md) |

Marko is pre-1.0 today, so fixes go into the newest release only.

## Principles

Marko is pragmatically opinionated. It has opinions, and nothing is locked.

- **True modularity.** Everything is a module, including the framework. Install only the parts you need.
- **Extensibility built in.** Plugins and preferences work on every class, and observers react to any event. There's no list of approved extension points.
- **Explicit over implicit.** No magic methods, no hidden conventions, and no generated code. What you write is what runs.
- **One opinionated way.** Every job has one recommended way to do it, and the docs show that way. You still get sharp knives: when your project needs something else, you can do it.
- **Loud errors.** Nothing fails silently. Every error says what went wrong and how to fix it.

## Where you might be coming from

| If you know | You'll recognize | What's different |
|---|---|---|
| **Magento** | Modules, plugins, preferences, and observers | No XML, no generated code to manage, and a small core instead of a whole platform |
| **Shopify** | A store assembled from a theme and apps | Plain PHP instead of Liquid, your own server instead of a rented one, and nothing you can't change |
| **Laravel** | Clean APIs and a fast start | Dependencies you can see instead of facades, and packages you can change from the outside |
| **Drupal** | A site assembled from modules | Plain PHP instead of YAML files, and no hook names to learn |
| **WordPress** | Features you add by dropping in a folder | Change any class, not only the places that offer a hook |

There are guides for [Magento](https://marko.build/docs/guides/coming-from-magento/) and [Laravel](https://marko.build/docs/guides/coming-from-laravel/) developers.

## Packages

Start with a small core and add what you need: databases, caching, queues, mail, authentication, search, an admin panel, and more. [Browse all packages](https://marko.build/docs/packages/).

## Status

Marko needs PHP 8.6.0+ and Composer 2.x. It is in **active development**: the architecture is settled, and APIs may still change before 1.0.

## Sponsors

Marko is free and MIT licensed. [Sponsor its development](https://github.com/sponsors/markshust).

## Contributing

All packages live under `packages/` and are tested together.

```bash
git clone https://github.com/marko-php/marko.git
cd marko
composer install
composer test
```

## Credits

Created by [Mark Shust](https://markshust.com). Licensed under the [MIT License](LICENSE).
