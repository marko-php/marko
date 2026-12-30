---
title: marko/translation-file
description: File-based translation loader — reads translation arrays from PHP files organized by locale and group.
---

File-based translation loader --- reads translation arrays from PHP files organized by locale and group. Implements `TranslationLoaderInterface` from [`marko/translation`](/docs/packages/translation/) by loading translations from PHP files on disk. Files are organized as `lang/{locale}/{group}.php` and return associative arrays. Results are cached in memory after first load. Package translations are supported via registered namespaces.

## Installation

```bash
composer require marko/translation-file
```

This package provides the file-based implementation for [`marko/translation`](/docs/packages/translation/).

## Usage

### Translation File Structure

Place translation files under `lang/` in your module:

```
mymodule/
  lang/
    en/
      messages.php
      validation.php
    fr/
      messages.php
```

Each file returns an array of key-value pairs:

```php title="lang/en/messages.php"
<?php

declare(strict_types=1);

return [
    'welcome' => 'Welcome to our site!',
    'hello' => 'Hello, :name!',
    'items' => 'zero:No items|one:One item|other::count items',
];
```

Nested keys are supported:

```php title="lang/en/messages.php"
<?php

declare(strict_types=1);

return [
    'auth' => [
        'login' => 'Log in',
        'logout' => 'Log out',
    ],
];
// Access via: $translator->get('messages.auth.login')
```

### Priority Order

The loader reads the `lang/` folder of every module, then the project's own `lang/` folder. Files merge key by key. When two sources set the same key, the one with the higher priority wins. From lowest to highest priority:

1. Modules in `vendor/`
2. Modules in `modules/`
3. Modules in `app/`
4. The project's own `lang/` folder

So a package can ship default text, and your project can change any single key without copying the whole file.

### Conflicts

Two modules from the same source (for example, two `vendor/` packages) may set the same key to different text. The loader does not guess. It throws a `TranslationException` that names the key, the locale and both files.

To settle it, set the key in an `app/` module or in the project's `lang/` folder. Either one has a higher priority, so the conflict is gone. You can also rename the key in one of the modules. Two modules that set the same key to the same value are not a conflict.

### Namespaces

Every module has a namespace automatically. It is the module's short name, the part of the name after the last `/`. A module named `acme/blog` is reachable as `blog`:

```php
// vendor/acme/blog/lang/en/posts.php is read for:
$translator->get('blog::posts.title');
```

A namespaced lookup reads only the modules with that short name. The project's own `lang/` folder is not part of it. Priority still applies between sources, so a module in `app/` with the same short name overrides one in `vendor/`. A conflict between two modules of the same source with the same short name is settled only by a module of a higher source with that short name. The project's `lang/` folder cannot settle it.

### Registering Namespaces

You only need `addNamespace()` for a translation folder that is not inside a module. Register it in a `boot` callback in your `module.php`:

```php title="module.php"
<?php

declare(strict_types=1);

use Marko\Translation\File\Loader\FileTranslationLoader;

return [
    'boot' => function (FileTranslationLoader $loader): void {
        $loader->addNamespace(
            'shared',
            dirname(__DIR__) . '/shared-lang',
        );
    },
];

// Now accessible as: $translator->get('shared::posts.title')
```

A registered path wins over the automatic namespace of a module with the same name. A namespace that is neither registered nor a module's short name throws a `TranslationException`.

### For Module Developers

You do not need to interact with the loader directly. Place your translation files in the `lang/` directory and use `TranslatorInterface` to retrieve them:

```php title="app/blog/src/Controller/PostController.php"
<?php

declare(strict_types=1);

namespace App\Blog\Controller;

use Marko\Translation\Contracts\TranslatorInterface;

readonly class PostController
{
    public function __construct(
        private TranslatorInterface $translator,
    ) {}

    public function index(): string
    {
        return $this->translator->get('posts.page_title');
    }
}
```

## API Reference

### FileTranslationLoader

`FileTranslationLoader` implements `TranslationLoaderInterface`. The module wiring fills in the constructor arguments, so you rarely build it yourself.

```php
<?php

declare(strict_types=1);

namespace Marko\Translation\File\Loader;

use Marko\Translation\File\Loader\NamespaceRegistry;
use Marko\Translation\Contracts\TranslationLoaderInterface;

class FileTranslationLoader implements TranslationLoaderInterface
{
    public function __construct(
        private readonly string $basePath,
        private readonly array $modulePaths = [],
        private readonly array $moduleTiers = [],
        private readonly NamespaceRegistry $namespaceRegistry = new NamespaceRegistry(),
    ) {}

    public function load(
        string $locale,
        string $group,
        ?string $namespace = null,
    ): array;
    public function addNamespace(
        string $namespace,
        string $path,
    ): void;
}
```

| Method | Description |
|---|---|
| `load(string $locale, string $group, ?string $namespace = null): array` | Load translations for a locale and group, optionally scoped by namespace. Returns a cached result on subsequent calls. |
| `addNamespace(string $namespace, string $path): void` | Register a namespace with its language directory path for `namespace::group.key` lookups. |

| Argument | Description |
|---|---|
| `basePath` | The project root. The project's own translations are read from `{basePath}/lang`. |
| `modulePaths` | Module name => module path. Each module's `lang/` folder is read. |
| `moduleTiers` | Module name => source tier: vendor `0`, `modules/` `1`, `app/` `2`. A missing module is tier `0`. |
| `namespaceRegistry` | The shared registry that holds namespaces added with `addNamespace()`. |

If a namespace is used but is neither registered nor a module's short name, a `TranslationException` is thrown with a helpful suggestion to register it. Two modules of the same source that set the same key differently also throw a `TranslationException`.

Locale, group, and namespace path segments are validated against the pattern `^[A-Za-z0-9_-]+$` before any file path is constructed. Segments containing path traversal characters or other unsafe characters throw `TranslationException` loudly rather than attempting to load the file.
