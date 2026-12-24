# Module Development Guide

How to create and configure Marko modules.

---

## Quick Start

A minimal Marko module requires only a `composer.json` with two things:

```json
{
    "name": "vendor/package-name",
    "extra": {
        "marko": {
            "module": true
        }
    }
}
```

That's it. Drop this in `app/`, `modules/`, or publish to Packagist and the framework discovers it automatically. An `app/` folder that has a `module.php` or a `src/` directory but not this flag fails the boot with a `ModuleException`; set `"module": false` to keep such a folder out on purpose.

---

## composer.json Structure

### Required Fields

| Field                | Purpose                                           |
|----------------------|---------------------------------------------------|
| `name`               | Composer package name (vendor/package format)     |
| `extra.marko.module` | Must be `true` to be recognized as a Marko module |

### Recommended Fields

```json
{
    "name": "acme/blog",
    "description": "Blog functionality for my application",
    "type": "library",
    "license": "MIT",
    "require": {
        "php": "^8.6.0",
        "marko/core": "^1.0"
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

### The `extra.marko` Section

The `extra.marko` object tells the framework this package is a Marko module:

```json
{
    "extra": {
        "marko": {
            "module": true
        }
    }
}
```

Without `"module": true`, a package in `vendor/` is treated as a regular Composer dependency and won't be loaded by the module system.

### Classes from Other Marko Packages

Code that names a class which is not there is an error. A class that uses a Marko parent class, interface, trait or attribute must have that package in `require`. A Marko attribute that cannot be loaded, or whose `use` line is missing, stops the boot and `discovery:cache` with a `ModuleException`. A package that is only in `require-dev` is not there after `composer install --no-dev`, so code that production loads must not use it.

The one exception is an optional integration. List the package under `suggest` in `composer.json`. When it is not installed, discovery skips a class file that cannot be loaded for a missing parent class, interface or trait of that package. A class that does load is still checked for attributes, so listing a package under `suggest` does not excuse a missing attribute class on it. `discovery:cache` lists the skipped files. Plugin lists and switches in `module.php` follow the same rule: an entry for a missing class of a suggested package that is not installed is skipped. Outside `marko/*`, the package is matched from the first two namespace segments (`Acme\GiftWrap\...` is `acme/gift-wrap`).

### Full Example

A complete module composer.json with all common fields:

```json
{
    "name": "acme/payment-stripe",
    "description": "Stripe payment integration for Marko",
    "type": "library",
    "license": "MIT",
    "version": "1.0.0",
    "require": {
        "php": "^8.6.0",
        "marko/core": "^1.0",
        "stripe/stripe-php": "^10.0"
    },
    "require-dev": {
        "pestphp/pest": "^5.3"
    },
    "autoload": {
        "psr-4": {
            "Acme\\Payment\\Stripe\\": "src/"
        }
    },
    "autoload-dev": {
        "psr-4": {
            "Acme\\Payment\\Stripe\\Tests\\": "tests/"
        }
    },
    "config": {
        "allow-plugins": {
            "pestphp/pest-plugin": true
        }
    },
    "extra": {
        "marko": {
            "module": true
        }
    }
}
```

---

## module.php (Optional)

The `module.php` file provides Marko-specific configuration. It's optional—only create it when you need one of the options below. An unknown key throws a `ModuleException`.

### Location

Place `module.php` in the module root, next to `composer.json`:

```
my-module/
  composer.json
  module.php      ← Here
  src/
```

### Structure

```php
<?php

declare(strict_types=1);

return [
    'enabled' => true,
    'bindings' => [
        // Interface => Implementation mappings
    ],
];
```

### Available Options

| Option     | Type  | Default | Purpose                              |
|------------|-------|---------|--------------------------------------|
| `enabled`  | bool  | `true`  | Set to `false` to disable the module |
| `bindings` | array | `[]`    | Interface to implementation mappings |
| `fallbacks` | array | `[]`  | Interface to backup implementation mappings, used only when no module binds the interface |
| `singletons` | array | `[]`  | Classes and interfaces built once and shared |
| `sequence` | array | `[]`    | Load order hints: `after` and `before` lists of module names |
| `boot` | `Closure` | `null`  | Runs after all bindings and fallbacks are registered; its parameters are injected |
| `shutdown` | `Closure` | `null` | Runs in `Application::shutdown()`, in reverse load order; its parameters are injected |
| `globalMiddleware` | array | `[]` | Global HTTP middleware classes |
| `discovery` | array | `[]`   | Discovery cache contributor classes |
| `plugins` | array | `[]` | Plugin order lists (`before`, `after`, with the `OtherPlugins::class` marker) and switches (`disabled`, `enabled`), by target class and method. See "Plugin System" in `architecture.md` |
| `disabledPlugins` | array | `[]` | Plugin classes to turn off everywhere |
| `enabledPlugins` | array | `[]` | Plugin classes to turn back on everywhere |
| `arguments` | array | `[]`   | Constructor argument values by class and parameter name; unlisted parameters autowire. Values: a class name, a literal, an enum case, `null`, or a closure factory `fn (ContainerInterface $c) => ...`. Prefer over a closure binding |

### Simple Bindings

Map interfaces to concrete implementations:

```php
return [
    'enabled' => true,
    'bindings' => [
        PaymentInterface::class => StripePayment::class,
        NotificationInterface::class => EmailNotification::class,
    ],
];
```

### Factory Bindings

To give a class values from config, bind the interface to the class and set the values with `arguments`. The container still builds the class, so Preferences and plugins apply. A value that needs a service is a closure that receives the container:

```php
use App\Cache\FileStore;
use Marko\Cache\Config\CacheConfig;
use Marko\Cache\Contracts\CacheInterface;
use Marko\Core\Container\ContainerInterface;

return [
    'enabled' => true,
    'bindings' => [
        CacheInterface::class => FileStore::class,
    ],
    'arguments' => [
        FileStore::class => [
            'path' => fn (ContainerInterface $container): string => $container->get(CacheConfig::class)->path(),
        ],
    ],
];
```

Use a closure binding only when the construction has real branching. A closure binding that calls `new` bypasses Preferences on that class. Plugins still run on the object it returns.

For values known only at runtime, inject `Marko\Core\Container\ObjectFactoryInterface` and call `make(FileStore::class, ['path' => $path])`. Use `new` for values (entities, messages, records), never for services.

### Fallbacks

`fallbacks` takes the same values as `bindings`, but the container uses an entry only when no module binds the interface. Any binding beats any fallback, at any priority and in any load order. Use it when the package only provides a backup:

```php
// marko/errors-simple/module.php
return [
    'fallbacks' => [
        ErrorHandlerInterface::class => SimpleErrorHandler::class,
    ],
];
```

Ask: am I choosing the implementation, or only providing a backup? If unsure, use `bindings`. Driver packages bind (the app chooses one). A package that implements the interface and expects to be the answer binds. A base package that ships its own backup, which a driver should replace, declares a fallback. Do not detect a sibling package in `module.php` to pick between implementations: bind in one package and declare the fallback in the other.

Two fallbacks for one interface at the same priority throw a `BindingConflictException` while nothing binds it. Bind the interface in an app module to settle it. A map-style `singletons` entry counts as a binding; a list-style entry shares a fallback too.

### Disabling a Module

```php
return [
    'enabled' => false,
];
```

---

## Directory Structure

### Standard Layout

```
my-module/
  composer.json        # Required: package metadata + extra.marko.module
  module.php           # Optional: bindings, enabled flag
  src/                 # PHP source code (PSR-4 root)
    Controllers/
    Entity/
    Repositories/
    Services/
    Plugins/
    Observers/
    Seed/              # Database seeders (discovered automatically)
  config/              # Configuration files
  resources/           # Views, translations, assets
  tests/               # Module tests
```

### Special Directories

| Directory    | Purpose             | Discovery                       |
|--------------|---------------------|---------------------------------|
| `src/`       | PHP source code     | Via Composer autoload           |
| `src/Seed/`  | Database seeders    | Scanned for `#[Seeder]` classes |
| `config/`    | Configuration files | Loaded by config system         |
| `resources/` | Views, assets       | Accessed via view system        |

### Config Classes

Describe a module's config as a `#[ConfigSection('name')]` class in `src/Config/` with public properties, one per key. A class that has to work something out when asked keeps methods: a lookup by name, another service (like `CacheConfig::path()` above), another package's section, or a check that can only run on use. Test: "Can I fill in every property from this one config file, without asking anything else?" If so, it is a section class. An empty secret or a setting of an unused feature never stops a boot, so check it where the value is used.

---

## Module Locations

Modules can live in three places, with later locations taking priority:

| Location   | Priority | Use Case                                  |
|------------|----------|-------------------------------------------|
| `vendor/`  | Lowest   | Composer-installed packages               |
| `modules/` | Middle   | Manual installs, shared code, client work |
| `app/`     | Highest  | Your application modules                  |

### Discovery Depths

- `vendor/*/*/` — Two levels deep (vendor/package)
- `modules/**/` — Recursive (any depth)
- `app/*/` — One level deep

### Override Priority

When the same binding exists in multiple modules, or the same Preference for a class, later locations win. Two modules in the same location are a conflict and fail the boot. A fallback loses to any binding, whatever its location:

1. `vendor/acme/blog` defines `BlogServiceInterface => BasicBlog`
2. `app/blog` defines `BlogServiceInterface => CustomBlog`
3. Result: `CustomBlog` is used (app wins)

---

## Naming Conventions

### Package Names

Use Composer's vendor/package format:

```
acme/blog           ✓ Good
acme/payment-stripe ✓ Good
AcmeBlog            ✗ Wrong (not vendor/package)
acme_blog           ✗ Wrong (underscore)
```

### Namespaces

Follow PSR-4, matching your autoload configuration:

```json
{
    "name": "acme/blog",
    "autoload": {
        "psr-4": {
            "Acme\\Blog\\": "src/"
        }
    }
}
```

### App Modules

For modules in `app/`, use `App` as the vendor namespace:

```json
{
    "name": "app/blog",
    "autoload": {
        "psr-4": {
            "App\\Blog\\": "src/"
        }
    }
}
```

---

## Examples

### Minimal Module

The smallest possible module:

```
app/my-feature/
  composer.json
```

```json
{
    "name": "app/my-feature",
    "extra": {
        "marko": {
            "module": true
        }
    }
}
```

### Module with Bindings

```
app/payments/
  composer.json
  module.php
  src/
    StripePayment.php
```

**composer.json:**
```json
{
    "name": "app/payments",
    "autoload": {
        "psr-4": {
            "App\\Payments\\": "src/"
        }
    },
    "extra": {
        "marko": {
            "module": true
        }
    }
}
```

**module.php:**
```php
<?php

declare(strict_types=1);

use App\Payments\StripePayment;
use Marko\Payment\PaymentInterface;

return [
    'bindings' => [
        PaymentInterface::class => StripePayment::class,
    ],
];
```

### Module with Seeders

```
app/blog/
  composer.json
  src/
    Seed/
      PostSeeder.php
```

**composer.json:**
```json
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

**src/Seed/PostSeeder.php:**
```php
<?php

declare(strict_types=1);

namespace App\Blog\Seed;

use App\Blog\Entity\Post;
use App\Blog\Repositories\PostRepository;
use Marko\Database\Seed\Seeder;
use Marko\Database\Seed\SeederInterface;

/** @noinspection PhpUnused */
#[Seeder(name: 'posts', order: 1)]
class PostSeeder implements SeederInterface
{
    public function __construct(
        private PostRepository $repository,
    ) {}

    public function run(): void
    {
        $post = new Post();
        $post->title = 'Hello World';
        $post->slug = 'hello-world';
        $post->content = 'Welcome to my blog!';
        $post->createdAt = date('Y-m-d H:i:s');

        $this->repository->save($post);
    }
}
```

Run with: `marko db:seed`

---

## Common Mistakes

### Missing `extra.marko.module`

`// WRONG - won't be discovered as a module`

```json
{
    "name": "acme/blog",
    "type": "marko-module"
}
```

`// CORRECT`

```json
{
    "name": "acme/blog",
    "extra": {
        "marko": {
            "module": true
        }
    }
}
```

### Wrong Type Field

The `type` field doesn't affect Marko module discovery. Use `library` (the Composer default):

`// WRONG - type doesn't matter for Marko`

```json
{
    "type": "marko-module"
}
```

`// CORRECT - use standard type, add extra.marko`

```json
{
    "type": "library",
    "extra": {
        "marko": {
            "module": true
        }
    }
}
```

### Forgetting Autoload

If your module has PHP classes, you need autoload configuration:

```json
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

---

## Checklist

Before publishing or using a module:

- [ ] `composer.json` has `name` field
- [ ] `composer.json` has `extra.marko.module: true`
- [ ] Autoload configured if module has PHP classes
- [ ] `module.php` exists only if needed
- [ ] Directory structure follows conventions
- [ ] Seeders are in `src/Seed/` directory with `#[Seeder]` attribute
- [ ] A new package has a case in `tests/PackageApps/Cases/<package>.php`
- [ ] A change to a `module.php` is checked with `composer test:packages`
