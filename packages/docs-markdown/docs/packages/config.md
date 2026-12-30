---
title: marko/config
description: Type-safe configuration management with dot notation, automatic merging, and multi-tenant scope support.
---

The config package provides a centralized configuration system for Marko applications. Config files are plain PHP arrays that get automatically discovered, merged by priority, and accessed through a type-safe repository. Scoped configuration enables multi-tenant applications where each tenant can have different settings while sharing common defaults.

## When to Use This Package

**Use marko/config when:**

- **Installing modules with default config** — Modules ship sensible defaults in `vendor/*/config/`, and you override just what you need in your project-root `config/` (or an app module's `config/`)
- **Managing environment-specific settings** — Different database credentials, API keys, or feature flags for dev/staging/prod via `$_ENV`
- **Building multi-tenant applications** — Each tenant needs different settings (currency, locale, pricing) while sharing common defaults
- **Centralizing config access** — Inject `ConfigRepositoryInterface` anywhere instead of loading files directly

**You probably don't need this when:**

- A package loads its own config directly (e.g., `$config = require 'config/database.php'`)
- Your app is simple with no modules shipping default config to override
- You're not using environment variables for different environments

**Note:** Packages can always load config files directly with `require` — that's how `DatabaseConfig` works today. This package adds value when you need merging, scopes, or centralized access across multiple config sources.

```php
// Simple direct loading (no marko/config needed)
$config = require $paths->config . '/database.php';
$host = $config['host'];
```

## Installation

```bash
composer require marko/config
```

## Usage

### Design Philosophy

Config files are the **single source of truth**. All getter methods throw `ConfigNotFoundException` when a key is missing — there are no default parameter fallbacks. This ensures:

- Missing config fails loudly during development
- All configurable values are documented in config files
- No hidden defaults scattered through application code

If you need a default value, define it in the config file.

### Basic Config File

Config files are PHP files that return arrays. Place them in your module's `config/` directory.

```php title="config/database.php"
<?php

declare(strict_types=1);

return [
    'host' => 'localhost',
    'port' => 3306,
    'name' => 'my_app',
    'connection' => [
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
    ],
];
```

### Accessing Configuration

Inject `ConfigRepositoryInterface` to access configuration values.

```php
<?php

declare(strict_types=1);

namespace App\Database;

use Marko\Config\ConfigRepositoryInterface;
use PDO;

class DatabaseConnection
{
    public function __construct(
        private ConfigRepositoryInterface $configRepository,
    ) {}

    public function connect(): PDO
    {
        $host = $this->configRepository->get('database.host');
        $port = $this->configRepository->get('database.port');
        $name = $this->configRepository->get('database.name');
        $charset = $this->configRepository->get('database.connection.charset');

        return new PDO("mysql:host={$host};port={$port};dbname={$name};charset={$charset}");
    }
}
```

The repository is a shared instance (a singleton). Config files are discovered and loaded once, the first time anything resolves `ConfigRepositoryInterface`, and every class that injects it receives that same instance. The repository is read-only, so sharing it is also safe in long-running workers such as [marko/roadrunner](/docs/packages/roadrunner/). Because config is loaded once, changes to environment variables after that point are not picked up until the next process boot.

### Type-Safe Accessors

Use typed accessor methods to get values with automatic type validation. These methods throw `ConfigNotFoundException` when the key is missing and `ConfigException` on type mismatch.

`getInt()` accepts an `int` or a string of digits (`'8080'`); a float, `'1.5'` or `'1e3'` throws. `getBool()` accepts a `bool`, the ints `0` and `1`, or the strings `Env::bool()` accepts (`true`/`false`/`1`/`0`/`yes`/`no`/`on`/`off`, case-insensitive), so `'off'` reads as `false`. Any other value throws instead of being cast.

```php
<?php

declare(strict_types=1);

// Get string value (throws if not found or not a string)
$host = $config->getString('database.host');
$driver = $config->getString('database.driver');

// Other typed accessors
$port = $config->getInt('database.port');
$debug = $config->getBool('app.debug');
$rate = $config->getFloat('pricing.tax_rate');
$drivers = $config->getArray('cache.available_drivers');

// Check existence before accessing optional config
if ($config->has('feature.experimental')) {
    $enabled = $config->getBool('feature.experimental');
}
```

To read a whole section with its types checked at boot, use a [typed config object](#typed-config-objects).

### Dot Notation

Access nested configuration values using dot notation. The filename becomes the top-level key.

```php title="config/mail.php"
<?php

declare(strict_types=1);

return [
    'from' => [
        'address' => 'hello@example.com',
        'name' => 'My App',
    ],
];
```

```php
<?php

declare(strict_types=1);

// Access nested values (filename "mail" is the top-level key)
$address = $config->get('mail.from.address'); // 'hello@example.com'
$name = $config->get('mail.from.name'); // 'My App'
```

### Typed Config Objects

Instead of reading keys one by one, describe a whole section as a class. Mark it with `#[ConfigSection]` and give each constructor parameter the type its key must have:

```php title="app/blog/src/Config/BlogConfig.php"
<?php

declare(strict_types=1);

namespace App\Blog\Config;

use Marko\Config\Attributes\ConfigKey;
use Marko\Config\Attributes\ConfigSection;
use Marko\Config\Attributes\ListOf;
use Time\Duration;

#[ConfigSection('blog')]
readonly class BlogConfig
{
    public function __construct(
        public string $siteName,
        public int $postsPerPage,
        #[ListOf('string')] public array $allowedTags,
        #[ConfigKey('cache.ttl')] public Duration $cacheTtl,
        public ?string $analyticsId,
    ) {}
}
```

```php title="config/blog.php"
<?php

declare(strict_types=1);

use Marko\Config\Env;
use Marko\Config\Range;

return [
    'site_name' => 'My Blog',
    'posts_per_page' => Env::int('BLOG_POSTS_PER_PAGE', 10, Range::atLeast(1)),
    'allowed_tags' => ['php', 'marko'],
    'cache' => ['ttl' => 3600], // seconds
    'analytics_id' => Env::nullableString('BLOG_ANALYTICS_ID'),
];
```

Inject the class where you need it. The container builds it from the config repository, once, and gives everyone the same object:

```php title="app/blog/src/Service/PostList.php"
<?php

declare(strict_types=1);

namespace App\Blog\Service;

use App\Blog\Config\BlogConfig;

readonly class PostList
{
    public function __construct(
        private BlogConfig $blogConfig,
    ) {}

    public function pageSize(): int
    {
        return $this->blogConfig->postsPerPage;
    }
}
```

Each parameter reads the key with its name in snake_case (`$postsPerPage` reads `blog.posts_per_page`). `#[ConfigKey('cache.ttl')]` names another key, relative to the section. The section name can be a path too: `#[ConfigSection('mail.smtp')]`. Keys the class doesn't name are ignored, so several classes can read one section.

`#[ConfigSection]` implements core's [`BuildsInstanceInterface`](/docs/packages/core/#buildsinstanceinterface), so the container builds the class with `Marko\Config\ConfigHydrator` instead of autowiring its constructor.

#### Types

| Parameter | Config value |
|---|---|
| `string`, `int`, `float`, `bool`, `array` | Same rules as [the typed accessors](#type-safe-accessors): `'8080'` is an `int`, `'yes'` is a `bool` |
| `?string` and other nullable types | Also accepts `null`. The key must still exist |
| `#[ListOf('string')] array` | A list whose entries all have that type: `string`, `int`, `float`, `bool` or a backed enum class |
| A backed enum | The backing value, for example `'warning'` |
| `Time\Duration` | A whole number of seconds, or of minutes with `#[ConfigKey(unit: DurationUnit::Minutes)]` |
| A class with a nameless `#[ConfigSection]` | The keys below this one, see [nested sections](#nested-sections) |
| `mixed` | Anything, unchecked |

PHP has no type for the entries of an array, so a plain `array` accepts any array. Add `#[ListOf]` for a list; an array with keys is refused. For a map, check the entries in the constructor.

A negative or too large number for a `Duration` throws core's `InvalidDurationException`, naming the full key. A key that is missing, with no default on the parameter, throws `ConfigNotFoundException` naming the key and the parameter that needs it.

A parameter with a default value uses it when the key is missing. Avoid that: a default in the class is the hardcoded fallback that [Config File Conventions](#config-file-conventions) rule out, and it hides a key that should be in the config file. Put the value in the config file instead.

A class can check more than types. Throw from the constructor when a value can't be right on any machine, such as a page size of 0:

```php
use Marko\Config\Exceptions\ConfigException;

public function __construct(
    public int $postsPerPage,
) {
    if ($postsPerPage < 1) {
        throw new ConfigException(
            message: 'Configuration key "blog.posts_per_page" must be at least 1',
            context: "Got $postsPerPage",
            suggestion: 'Set it to the number of posts on one page, e.g. 10',
        );
    }
}
```

#### Properties or methods?

A class that only holds the settings of its own section is a `#[ConfigSection]` class with public properties. A class that has to work something out when asked keeps methods. Ask: "Can I fill in every property from this one config file, without asking anything else?" If so, it's a section class. Otherwise it has methods.

| The class needs | Use | Marko example |
|---|---|---|
| Only values from its own section | Properties | `CorsConfig`, `SessionConfig` |
| A check for a value that is wrong on any machine | Properties, with the check in the constructor | `PaginationConfig` refuses a `max_per_page` below 1 |
| A calculation on its own settings and an argument | Properties, plus a method | `PaginationConfig::clampPerPage()` |
| A lookup by name | Methods | `MailConfig::driverConfig($driver)` |
| Another service | Methods | `CacheConfig::path()` needs the `ProjectPaths` service |
| Another package's section | Methods | `PageCacheConfig::bypassCookies()` reads the session package's section |
| A check that can only run on use | Methods | `TwoFactorConfig::issuer()` is checked only when two-factor authentication is used |

Code reads a section class through its properties:

```php
$cookieName = $this->sessionConfig->cookieName;
```

A class that looks up a value by name can't list its values as parameters, so it injects the repository and keeps a method:

```php
<?php

declare(strict_types=1);

namespace Marko\Mail\Config;

use Marko\Config\ConfigRepositoryInterface;

readonly class MailConfig
{
    public function __construct(
        private ConfigRepositoryInterface $config,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function driverConfig(
        string $driver,
    ): array {
        return $this->config->getArray("mail.$driver");
    }
}
```

An empty secret or a setting of an unused feature never stops a boot. Leave that check where the value is used, as for the optional secrets under [Checked at boot](#checked-at-boot).

#### Nested sections

Group keys in a class with `#[ConfigSection]` and no name. It only exists inside another section object:

```php title="app/blog/src/Config/CommentLimits.php"
<?php

declare(strict_types=1);

namespace App\Blog\Config;

use Marko\Config\Attributes\ConfigSection;

#[ConfigSection]
readonly class CommentLimits
{
    public function __construct(
        public int $maxLength,
        public int $perHour,
    ) {}
}
```

```php title="app/blog/src/Config/BlogConfig.php"
<?php

declare(strict_types=1);

namespace App\Blog\Config;

use Marko\Config\Attributes\ConfigSection;

#[ConfigSection('blog')]
readonly class BlogConfig
{
    public function __construct(
        public CommentLimits $commentLimits, // blog.comment_limits.max_length, blog.comment_limits.per_hour
    ) {}
}
```

A section class with a name can't be nested: its keys would be ambiguous, and the class throws a `ConfigSectionException` that says so.

#### Checked at boot

Every class with a named `#[ConfigSection]` in an enabled module's `src/` is checked while the application boots: the container builds it from the config and drops the object. A missing key or a wrong type stops the boot with the full key, instead of failing on the first request that needs it:

```text
Configuration key "blog.posts_per_page" is not an integer
Expected integer, got string 'ten'
Ensure your config file returns an integer for this key. Read environment variables with Marko\Config\Env::int() so invalid values fail at boot.
```

The check covers the shape of the config, not whether a feature can work:

- **An optional secret doesn't stop the boot.** An empty string is a valid `string`. Check "is it set?" where the value is used, as Marko does for `ENCRYPTION_KEY` and `URL_SIGNING_KEY`, so an app that never uses the feature still boots.
- **The check loads every config file.** With at least one section class installed, an environment variable that `Env` can't parse stops every boot, console commands included.
- **A boot from the discovery cache doesn't check again.** `marko discovery:cache` boots live, so the cached values passed the check. Run it on every deploy. If you change a section class and skip it, a missing key fails when the object is first used.
- **An object you put into the container yourself isn't checked.** Neither is a class the container already built earlier in the boot.

#### One object per application

A section object is built once and never changes, also in a long-running worker. That has three consequences:

- **No scopes.** Values that differ per tenant can't live in a shared object. Read those with `ConfigRepositoryInterface` and a [scope](#scoped-configuration-multi-tenant). A key that exists only under `default` throws, and the message says so.
- **Tests set config before the object is built.** Build it yourself (`new BlogConfig(...)`), or put your own object into the container with `$container->instance()` in the `$configure` closure of `Application::initialize()`. Changing the repository later doesn't change an object that already exists. To build one from fake config, use the hydrator:

  ```php
  use App\Blog\Config\BlogConfig;
  use Marko\Config\ConfigHydrator;
  use Marko\Testing\Fake\FakeConfigRepository;

  $blogConfig = new ConfigHydrator(new FakeConfigRepository([
      'blog.site_name' => 'My Blog',
      // ...
  ]))->hydrate(BlogConfig::class);
  ```
- **Services don't belong in it.** A parameter of any other class type throws. Inject the service into the class that uses the config.

#### Replacing a section class

To extend a section class of a package, use a [Preference](/docs/concepts/preferences/) and repeat the attribute. PHP doesn't inherit class attributes, so without it the boot stops with a `ConfigSectionException`:

```php title="app/web/src/Config/AppCorsConfig.php"
<?php

declare(strict_types=1);

namespace App\Web\Config;

use Marko\Config\Attributes\ConfigSection;
use Marko\Core\Attributes\Preference;
use Marko\Cors\Config\CorsConfig;

#[Preference(replaces: CorsConfig::class)]
#[ConfigSection('cors')]
readonly class AppCorsConfig extends CorsConfig {}
```

To compute a value instead of reading it, give the replacement its own constructor and leave the attribute out. It's then an ordinary class that the container autowires:

```php title="app/cors/src/PartnerCorsConfig.php"
<?php

declare(strict_types=1);

namespace App\Cors;

use App\Cors\PartnerRepository;
use Marko\Config\ConfigHydrator;
use Marko\Core\Attributes\Preference;
use Marko\Cors\Config\CorsConfig;

#[Preference(replaces: CorsConfig::class)]
readonly class PartnerCorsConfig extends CorsConfig
{
    public function __construct(
        ConfigHydrator $configHydrator,
        PartnerRepository $partnerRepository,
    ) {
        $config = $configHydrator->hydrate(CorsConfig::class);

        parent::__construct(
            $config->paths,
            $partnerRepository->origins(),
            $config->allowedMethods,
            $config->allowedHeaders,
            $config->exposeHeaders,
            $config->supportsCredentials,
            $config->maxAge,
        );
    }
}
```

What doesn't work on a section class:

- **Plugins.** They intercept methods, and a section object is made of properties. A plugin for a method the class doesn't have stops boot with a `PluginException` that says the class has no such method, and that a property of that name can't be hooked.
- **A getter in a replacement.** Code reads the property, so a getter you override or add isn't called. The `ConfigSectionException` for a replacement that inherits the constructor says so: compute the value in a constructor of its own, as above.
- **`arguments` in `module.php`.** They throw an `ArgumentException`, because the values come from config. So do values passed to `make()`.
- **A Preference on a nested class.** Its section builds it, not the container.

A closure in `bindings` for the section class works. The config section itself is still checked at boot.

### Environment Variables

Read environment variables in config files with `Marko\Config\Env`. Each method returns a typed value and throws `ConfigException` when the variable holds something it can't parse, so a typo stops the boot instead of quietly becoming `0`, `false` or `true`. Config files load before the container exists, so `Env` is a plain class with static methods: import it and call it.

```php title="config/database.php"
<?php

declare(strict_types=1);

use Marko\Config\Env;
use Marko\Config\Range;

return [
    'host' => Env::string('DB_HOST', 'localhost'),
    'port' => Env::int('DB_PORT', 3306, Range::between(1, 65535)),
    'name' => Env::string('DB_NAME', 'my_app'),
    'username' => Env::string('DB_USERNAME', 'root'),
    'password' => Env::string('DB_PASSWORD', ''),
];
```

| Method | Returns | Accepts |
|---|---|---|
| `Env::string($name, $default)` | `string` | Any value, returned as is |
| `Env::nullableString($name, $default = null)` | `?string` | Any value, returned as is |
| `Env::int($name, $default, $range = null)` | `int` | Whole numbers written with digits, optionally signed (`3600`, `-5`). `abc`, `10s`, `1h`, `1.5` and `1e3` throw. |
| `Env::nullableInt($name, $default = null, $range = null)` | `?int` | Same as `int()`; returns `null` when unset |
| `Env::float($name, $default, $range = null)` | `float` | Numbers with a dot as the decimal separator (`1.5`, `2`, `1e3`). `abc`, `1,5`, `inf` and `nan` throw. |
| `Env::bool($name, $default)` | `bool` | `true`, `false`, `1`, `0`, `yes`, `no`, `on`, `off`, case-insensitive and trimmed. Anything else (`ture`, `enabled`) throws. |
| `Env::list($name, $default)` | `list<string>` | A comma-separated value. Items are trimmed and empty items are dropped (`a, b,,c` is `['a', 'b', 'c']`). |

How values are read:

- `$_ENV` is checked first, then `getenv()`. When [marko/env](/docs/packages/env/) is installed, real environment variables and `.env` entries are in `$_ENV` at boot, even when PHP's `variables_order` setting lacks `E`.
- **An unset variable or an empty value returns the default.** `KEY=` in `.env` means "use the default", not "use an empty string". The typed readers (`int`, `nullableInt`, `float`, `bool`, `list`) also treat a value of only spaces as unset. To make a string empty when its default isn't, change the value in your app's config file instead of the environment.
- **A variable name must not start with `HTTP_`.** Under CGI, PHP-FPM and mod_php a request header such as `Foo-Bar` reaches PHP as the environment-style variable `HTTP_FOO_BAR`, so a client could set any `HTTP_*` "environment variable". Every `Env` reader throws a `ConfigException` for such a name, whether or not it is set, and the message tells you to rename it. For example, use `GUZZLE_TIMEOUT`, not `HTTP_GUZZLE_TIMEOUT`.
- The default is returned as written and isn't checked against the range.
- `int`, `nullableInt`, and `float` take an optional [`Range`](#range) as their third argument. Use it to state the valid range where the value is read: `Env::int('PAGE_CACHE_TTL', 3600, Range::atLeast(0))` rejects `-1`. To set only a maximum, use `Range::atMost()`: `Env::int('PAGE_SIZE', 20, Range::atMost(100))`. When you skip the default of `nullableInt`, pass the range by name: `Env::nullableInt('SSE_MAX_CONNECTIONS', range: Range::atLeast(1))`.

A rejected value throws `ConfigException`. The message names the variable, the context shows the value and the suggestion lists the accepted forms. When the rejection happens while a config file loads, `ConfigLoader` rethrows it as a `ConfigLoadException` (a `ConfigException` subclass) whose message also names the file that read the variable. The original exception is its `getPrevious()`:

```text
Environment variable "PAGE_CACHE_TTL" must be an integer [file: /var/www/config/page-cache.php]
Got "1h"
Set PAGE_CACHE_TTL to a whole number written with digits only (no units, decimals or exponents) of 0 or greater, or remove it to use the default (3600).
```

Don't cast `$_ENV` values (`(int) ($_ENV['PORT'] ?? 80)`) or parse them with `filter_var()`: `(int) 'abc'` is `0` and an unrecognised `filter_var()` boolean is `false`, with no error. Every config file Marko ships reads its environment variables through `Env`. The global `env()` helper from `marko/env` was [removed in 0.9.0](/docs/packages/env/#removed-in-090-the-env-helper); that section maps each of its coercions to an `Env` method.

### Writing a secret to .env

`EnvFile` sets a generated secret in the project's `.env`. `marko encryption:key` and `marko routing:signing-key` use it, and a command of your own can too:

```php title="app/api/src/Command/GenerateApiSecretCommand.php"
<?php

declare(strict_types=1);

namespace App\Api\Command;

use Marko\Config\EnvFile;
use Marko\Core\Attributes\Command;
use Marko\Core\Command\CommandInterface;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;

#[Command(name: 'api:secret', description: 'Write a new API_SECRET to .env')]
readonly class GenerateApiSecretCommand implements CommandInterface
{
    public function __construct(
        private EnvFile $envFile,
    ) {}

    public function execute(
        Input $input,
        Output $output,
    ): int {
        $this->envFile->set('API_SECRET', bin2hex(random_bytes(32)));
        $output->writeLine('API_SECRET was written to ' . $this->envFile->path() . '.');

        return 0;
    }
}
```

- `set()` fills a variable that is missing or empty. A variable with only a [comment](/docs/packages/env/#env-file-format) (`KEY=  # note`) is empty.
- `rotate()` replaces a value and puts the old one first in a comma-separated previous-keys variable.

Both keep a comment that follows the value.

The file is replaced in one step, so it is never half written, and it keeps its owner, its mode and, when `.env` is a symlink, the link. Every refusal throws an `EnvFileException`, changes nothing and never shows a value:

- There is no `.env` file, or it can't be written.
- `set()`: the variable already has a value.
- The server's real environment sets the variable to something else. It wins over `.env`, so a new value there would have no effect.
- `rotate()`: the old value is not a usable key, or can't be one item of a comma-separated list.
- The value would be read back as something else: it contains a line break or whitespace followed by `#`, has spaces at either end, or starts and ends with a quote.
- Another process is changing the file.

### Scoped Configuration (Multi-tenant)

For multi-tenant applications, structure config with `default` and `scopes` keys. A [typed config object](#one-object-per-application) holds one value per key for the whole application, so read scoped values with the repository.

```php title="config/store.php"
<?php

declare(strict_types=1);

return [
    'default' => [
        'currency' => 'USD',
        'locale' => 'en_US',
        'tax_rate' => 0.08,
        'shipping' => [
            'provider' => 'ups',
            'free_threshold' => 50.00,
        ],
    ],
    'scopes' => [
        'tenant-eu' => [
            'currency' => 'EUR',
            'locale' => 'de_DE',
            'tax_rate' => 0.19,
            'shipping' => [
                'provider' => 'dhl',
            ],
        ],
        'tenant-uk' => [
            'currency' => 'GBP',
            'locale' => 'en_GB',
            'tax_rate' => 0.20,
        ],
    ],
];
```

**Important:** The `default` and `scopes` keys are special — but only when you pass a scope parameter. Without a scope, the config is accessed directly.

```php
<?php

declare(strict_types=1);

// WITHOUT scope - accesses config directly (won't find values inside 'default')
$config->get('store.currency'); // throws ConfigNotFoundException - 'currency' is inside 'default', not at top level
$config->get('store.default.currency'); // 'USD' - explicit path works

// WITH scope - uses resolution order: scopes.{scope} → default → direct
$config->get('store.currency', scope: 'tenant-eu'); // 'EUR' (from scopes.tenant-eu)
$config->get('store.currency', scope: 'tenant-uk'); // 'GBP' (from scopes.tenant-uk)
$config->get('store.currency', scope: 'unknown');   // 'USD' (falls back to default)

// Scope-specific value with fallback to default
$config->getFloat('store.shipping.free_threshold', scope: 'tenant-eu'); // 50.00 (from default)

// Two ways to access default values directly (both work)
$config->get('store.default.shipping.provider'); // 'ups' (recommended - explicit path)
$config->get('store.shipping.provider', scope: 'default'); // 'ups' (works via fallback)
```

Create a scoped repository for cleaner code when working with a single tenant:

```php
<?php

declare(strict_types=1);

namespace App\Tenant;

use Marko\Config\ConfigRepositoryInterface;

class TenantService
{
    public function __construct(
        private ConfigRepositoryInterface $configRepository,
    ) {}

    public function handleRequest(string $tenantId): void
    {
        // Create a scoped repository for this tenant
        $tenantConfig = $this->configRepository->withScope($tenantId);

        // All calls automatically use the tenant's scope
        $currency = $tenantConfig->getString('store.currency');
        $locale = $tenantConfig->getString('store.locale');
        $taxRate = $tenantConfig->getFloat('store.tax_rate');
    }
}
```

## Config File Conventions

- Config files live in `config/` directories within modules
- File names become top-level config keys (`config/database.php` -> `database.*`)
- Files must return arrays
- Use `declare(strict_types=1)` in all config files
- **Default values belong in config files, not hardcoded in code** — Config files are the single source of truth. If a config key is missing, it should fail loudly, not fall back to a hardcoded default.

```php title="config/blog.php"
<?php

declare(strict_types=1);

return [
    'posts_per_page' => 10,
    'site_name' => 'My Blog',
];
```

```php
<?php
// CORRECT - no fallback, config file is the source of truth
public function getPostsPerPage(): int
{
    return $this->configRepository->getInt('blog.posts_per_page');
}

// WRONG - hardcoded fallback hides missing config
public function getPostsPerPage(): int
{
    return $this->configRepository->getInt('blog.posts_per_page', 10);
}
```

## Merge Priority

Config files are merged in order of increasing priority:

1. **Vendor modules** (lowest priority) — `vendor/*/*/config/*.php`
2. **Local modules** — `modules/**/config/*.php`
3. **App modules** — `app/*/config/*.php`
4. **Project config** (highest priority) — `config/*.php`

Later sources override earlier ones. Within one of the first three tiers, modules merge in load order. Module `config/` files ship defaults with the module's code, and the project-root `config/` holds settings for your installation. See [Which config location to use](/docs/getting-started/configuration/#which-config-location-to-use). For associative arrays, values are recursively merged. For indexed arrays, later values replace earlier ones entirely.

```php title="vendor/acme/blog/config/blog.php"
<?php

declare(strict_types=1);

return [
    'posts_per_page' => 10,
    'cache_ttl' => 3600,
];
```

```php title="config/blog.php"
<?php

declare(strict_types=1);

return [
    'posts_per_page' => 20, // Overrides vendor value
    // cache_ttl remains 3600 from vendor
];
```

`null` is an ordinary value. Setting a key to `null` overrides the lower-priority value with `null` and keeps the key, so `has()` returns `true` and `get()` returns `null`. This is what an `Env::nullableString()` that reads an unset variable produces, and what package defaults such as `'secure' => null` rely on.

To remove a key defined by a lower-priority config, set it to `new RemoveKey()`:

```php title="config/blog.php"
<?php

declare(strict_types=1);

use Marko\Config\RemoveKey;

return [
    'deprecated_feature' => new RemoveKey(), // Removes this key entirely
    'cache_ttl' => null, // Keeps the key, with the value null
];
```

The merger drops every `RemoveKey` marker, including ones for keys no lower-priority file defines, so a marker is never stored as a config value. Reading a removed key throws `ConfigNotFoundException`, the same as any key that was never defined.

## Config Caching

In production, `marko discovery:cache` also compiles your config. `marko/config` declares `Marko\Config\Discovery\ConfigCacheContributor` under the `discovery` key of its `module.php`, so the [discovery cache](/docs/packages/core/#discovery-cache) gets a `config` section holding the merged result of every config file. On a cached boot, `ConfigRepositoryInterface` is built from that section: no config directory is scanned, no config file is `require`d and nothing is merged. `ConfigRepository` behaves the same either way.

There's no separate `config:cache` command. Run `discovery:cache` on every deploy (see [Deploying to production](/docs/packages/core/#deploying-to-production)), and `marko discovery:clear` to go back to loading config live. In a development environment the discovery cache is always bypassed, so config edits take effect on the next request.

### Config values must be plain data

The cache is written with `var_export()`, so config values may only be strings, numbers, booleans, `null` and arrays. A closure or object anywhere in the merged config makes `discovery:cache` fail with a `ConfigCacheException` naming the config key and the file it came from:

```text
Config value 'payments.resolver' in /var/www/config/payments.php is a Closure and cannot be stored in the discovery cache
```

Store a class name instead and resolve it through the container where you use it. A closure in a module's config file is fine when a later file (your project `config/` file, say) replaces it with a plain value.

### Environment variables are fixed when the cache is built

Config files run once, during `discovery:cache`, so every value they read from the environment is fixed at that moment. To keep that from going unnoticed, every variable a config file reads while the cache is compiled is recorded, and the `config` section stores those names with a hash of their values. That covers reads through `Env` and the variables the core-owned `config/discovery.php` reads through `DiscoveryEnvironment`: `MARKO_ENV`, `APP_ENV`, `DISCOVERY_CACHE_ENABLED` and `DISCOVERY_CACHE_PATH`. On a cached boot the hashes are recomputed from the current environment (no file reads). This happens when `ConfigRepositoryInterface` is first resolved. If any differ, it throws `ConfigCacheException`, a `DiscoveryCacheException`, naming the changed variables:

```text
Environment variables changed since the discovery cache was built: DB_PASSWORD, MAIL_HOST
```

Run `marko discovery:cache` again after changing an environment variable. Config is never rebuilt silently and stale values are never used.

A cached boot also skips the [boot check of typed config objects](#checked-at-boot), because `discovery:cache` boots live and ran it.

- `.env` is still loaded on a cached boot: the boot gate reads `APP_ENV` and `DISCOVERY_CACHE_ENABLED` before the cache is loaded. What a cached boot skips is evaluating config files.
- Reads through `Env`, `AppEnvironment` and `DiscoveryEnvironment` are tracked. A config file that reads `$_ENV[...]` or `getenv()` directly has its value fixed without any check, which is one more reason to [read environment variables with `Env`](#environment-variables).
- The cache file holds resolved values, including secrets such as database passwords and app keys. `discovery:cache` writes it with mode `0600` (readable and writable by its owner only). Keep it out of version control and build artifacts you share.

### What marks the cache as stale

Editing, adding or removing a file in the root `config/` directory makes boot throw a stale `DiscoveryCacheException`. Config files in vendor packages change only through Composer, which the cache already detects. Config files inside `modules/` and `app/` modules aren't tracked, the same as code in those modules, so recompile the cache on every deploy.

## Replacing the Repository

`ConfigRepository` takes the merged config array, which the container can't autowire, so replace it with a binding rather than a Preference. `ConfigRepository` is a `readonly` class, so a subclass must be `readonly` too:

```php title="app/settings/src/LoggedConfigRepository.php"
<?php

declare(strict_types=1);

namespace App\Settings;

use Marko\Config\ConfigRepository;

readonly class LoggedConfigRepository extends ConfigRepository
{
    public function get(
        string $key,
        ?string $scope = null,
    ): mixed {
        error_log("Config read: $key");

        return parent::get($key, $scope);
    }
}
```

Bind it in your app module. The closure builds the default repository, then passes its values on:

```php title="app/settings/module.php"
<?php

declare(strict_types=1);

use App\Settings\LoggedConfigRepository;
use Marko\Config\ConfigModuleOrder;
use Marko\Config\ConfigRepositoryInterface;
use Marko\Config\ConfigServiceProvider;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Discovery\CachedDiscovery;
use Marko\Core\Module\ModuleRepositoryInterface;
use Marko\Core\Path\ProjectPaths;

return [
    'bindings' => [
        ConfigRepositoryInterface::class => function (ContainerInterface $container): ConfigRepositoryInterface {
            $modules = $container->get(ModuleRepositoryInterface::class);

            $config = $container->get(ConfigServiceProvider::class)->createRepository(
                modulePaths: $container->get(ConfigModuleOrder::class)->paths($modules->all()),
                rootConfigPath: $container->get(ProjectPaths::class)->config,
                cachedDiscovery: $container->get(CachedDiscovery::class),
            );

            return new LoggedConfigRepository($config->all());
        },
    ],
];
```

`withScope()` returns a plain `ConfigRepository`. Override it as well if scoped repositories need the same behavior.

## API Reference

### ConfigRepositoryInterface

```php
public function get(
    string $key,
    ?string $scope = null,
): mixed
public function has(
    string $key,
    ?string $scope = null,
): bool
public function getString(
    string $key,
    ?string $scope = null,
): string
public function getInt(
    string $key,
    ?string $scope = null,
): int
public function getBool(
    string $key,
    ?string $scope = null,
): bool
public function getFloat(
    string $key,
    ?string $scope = null,
): float
public function getArray(
    string $key,
    ?string $scope = null,
): array
public function all(?string $scope = null): array
public function withScope(string $scope): ConfigRepositoryInterface
```

All getter methods throw `ConfigNotFoundException` when the key does not exist. Use `has()` to check for existence before accessing, or define all defaults in your config files.

### Env

```php
public static function string(
    string $name,
    string $default,
): string
public static function nullableString(
    string $name,
    ?string $default = null,
): ?string
public static function int(
    string $name,
    int $default,
    ?Range $range = null,
): int
public static function nullableInt(
    string $name,
    ?int $default = null,
    ?Range $range = null,
): ?int
public static function float(
    string $name,
    float $default,
    ?Range $range = null,
): float
public static function bool(
    string $name,
    bool $default,
): bool
public static function list(
    string $name,
    array $default,
): array
```

`Env::TRUE_VALUES` and `Env::FALSE_VALUES` hold the accepted boolean tokens. Every method throws `ConfigException` for a value it can't parse or one outside its range.

The [config cache](#config-caching) uses these to track which variables the config files read:

```php
public static function startRecording(): void
public static function stopRecording(): array
public static function isRecording(): bool
public static function valueHashes(array $names): array
```

`startRecording()` throws `ConfigException` when already recording, and `stopRecording()` when not recording. `stopRecording()` returns the names read since `startRecording()`, once each, in first-read order. That includes variables read through `Env` and through the `marko/core` readers (`AppEnvironment`, `DiscoveryEnvironment`), because `Env` records into core's [`EnvironmentVariables`](/docs/packages/core/#environmentvariables). `valueHashes()` returns a hash of each variable's current value keyed by name. An empty variable hashes differently from an unset one: `Env` reads both as unset, but `DiscoveryEnvironment` does not (an empty `DISCOVERY_CACHE_ENABLED` disables the cache).

### Range

The accepted range of a number read by `Env::int()`, `Env::nullableInt()`, or `Env::float()`. Build one with a static constructor:

```php
public static function between(
    int|float $min,
    int|float $max,
): self
public static function atLeast(int|float $min): self
public static function atMost(int|float $max): self
```

Bounds are inclusive. `between()` throws `ConfigException` when the minimum is greater than the maximum.

```php
use Marko\Config\Env;
use Marko\Config\Range;

$pageSize = Env::int('PAGE_SIZE', 20, Range::between(1, 100));
```

### EnvFile

```php
public function path(): string
public function set(
    string $name,
    string $value,
): void
public function rotate(
    string $name,
    string $value,
    string $previousName,
    callable $accepts,
): void
```

`path()` is the project's `.env`. `set()` throws `EnvFileException` when the variable already has a value. `rotate()` replaces `$name` and puts the old value first in `$previousName`; `$accepts` receives the old value and returns whether it is a usable key, and `rotate()` throws `EnvFileException` when it returns `false`. Both throw `EnvFileException` for the other refusals listed in [Writing a secret to .env](#writing-a-secret-to-env).

### ConfigLoader

```php
public function load(string $filePath): array
public function loadIfExists(string $filePath): ?array
```

Load errors throw `ConfigLoadException`, whose message ends with `[file: <path>]`: a missing file, a file that doesn't return an array, a syntax error, and any exception implementing [`DetailedExceptionInterface`](/docs/packages/core/#detailedexceptioninterface), `MarkoException` included, that the file throws while it runs (an `Env` rejection, for example). For the last case the message, context and suggestion are the original's, and `getPrevious()` returns the original. Other throwables, such as `TypeError`, pass through unchanged.

### ConfigMerger

```php
public function merge(
    array $base,
    array $override,
): array
public function mergeAll(array ...$configs): array
```

Associative arrays merge recursively; any other value, `null` included, replaces the base value. A `RemoveKey` value removes the key (see [Merge Priority](#merge-priority)).

### RemoveKey

```php
new \Marko\Config\RemoveKey()
```

A marker for a config value that deletes the key from the lower-priority config. It never appears in the merged config.

### ConfigDiscovery

```php
public function discover(
    array $modulePaths,
    string $rootConfigPath,
): array
public function files(
    array $modulePaths,
    string $rootConfigPath,
): array
```

`files()` lists every config file in merge order: each module's `config/*.php`, then the root config directory. `discover()` loads and merges them in that order. Pass `$modulePaths` already ordered; `Marko\Config\ConfigModuleOrder::paths()` takes the enabled modules in load order and returns their paths sorted by source tier (vendor, then `modules/`, then `app/`), keeping load order within a tier. The config module and `ConfigCacheContributor` both use it, so live and cached boots merge identically.

### ConfigServiceProvider

```php
public function createRepository(
    array $modulePaths,
    string $rootConfigPath,
    ?CachedDiscovery $cachedDiscovery = null,
): ConfigRepositoryInterface
```

When `$cachedDiscovery` comes from a boot that used the discovery cache, the repository is built from its `config` section. Otherwise config files are discovered and merged live.

### ConfigCacheContributor

`Marko\Config\Discovery\ConfigCacheContributor` implements `Marko\Core\Discovery\DiscoveryCacheContributorInterface` with the key `config` (`ConfigCacheContributor::KEY`). `compile()` runs `ConfigDiscovery::discover()` over the enabled modules and the root config directory while `Env` records the variables read. `Marko\Config\Discovery\ConfigCacheSection` builds the section from the result and reads it back on a cached boot, checking the recorded variables against the current environment.

### ConfigSection

```php
use Marko\Config\Attributes\ConfigSection;

#[ConfigSection(?string $name = null)]
```

A class attribute that marks the class as the typed object of the config section `$name`, a dotted prefix such as `cors` or `mail.smtp`. Without a name the class is a [nested section](#nested-sections). Implements `Marko\Core\Container\BuildsInstanceInterface`: its `build()` calls `ConfigHydrator::hydrate()` for the class.

### ConfigKey

```php
use Marko\Config\Attributes\ConfigKey;
use Marko\Config\DurationUnit;

#[ConfigKey(?string $key = null, ?DurationUnit $unit = null)]
```

A parameter attribute. `$key` names the key relative to the section and may contain dots; without it the key is the parameter name in snake_case. `$unit` applies to a `Time\Duration` parameter only and defaults to seconds; on any other type the class throws a `ConfigSectionException`.

### ListOf

```php
use Marko\Config\Attributes\ListOf;

#[ListOf(string $type)]
```

A parameter attribute for an `array` parameter. `$type` is `string`, `int`, `float`, `bool` or a backed enum class. Every entry is converted to it, and the config value must be a list.

### DurationUnit

```php
<?php

declare(strict_types=1);

namespace Marko\Config;

enum DurationUnit
{
    case Seconds;
    case Minutes;
}
```

What a whole number in config means for a `Time\Duration` parameter.

### ConfigHydrator

```php
public function hydrate(string $class): object
```

Builds `$class` from the config section its `#[ConfigSection]` names, and returns it. A class without the attribute, with a nameless section, or with a parameter type that can't be read from config throws a `ConfigSectionException`. A key that is missing throws `ConfigNotFoundException`, a value of the wrong type a `ConfigException`, and a negative or too large `Duration` core's `InvalidDurationException`. The container uses it for every `#[ConfigSection]` class. Take it from the container to build one object yourself, as in [Replacing a section class](#replacing-a-section-class). `Marko\Config\Observer\CheckConfigSectionsOnBoot` calls it for every named section class when the application boots.

### Exceptions

- `ConfigException` — Base exception for configuration errors
- `ConfigNotFoundException` — Thrown when a required key is not found
- `ConfigSectionException`: a `ConfigException` thrown when a section class can't be built from config: no attribute, a nameless or nested named section, a parameter type that can't be read, a misplaced `#[ListOf]` or unit, a list with keys, an unknown enum value, a key that exists only under `default`, or a Preference that inherits the constructor without repeating the attribute
- `ConfigLoadException` — Thrown when a config file cannot be loaded
- `ConfigCacheException` — A `DiscoveryCacheException` thrown when a config value can't be cached (a closure or object) or when an environment variable read through `Env` changed after the cache was built
- `EnvFileException` — A `ConfigException` thrown when `EnvFile` refuses a write, or when `--force` is used without `--write`. Its messages never contain a value
