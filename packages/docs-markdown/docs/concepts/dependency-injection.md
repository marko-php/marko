---
title: Dependency Injection
description: How Marko's DI container resolves dependencies automatically.
---

Marko has a built-in dependency injection container that resolves classes and interfaces automatically. You rarely interact with the container directly — just type-hint your constructor parameters and Marko wires everything together.

## Constructor Injection

The primary way to receive dependencies is through constructor injection:

```php
<?php

declare(strict_types=1);

namespace App\Blog\Service;

use Marko\Cache\Contracts\CacheInterface;
use Marko\Database\Connection\ConnectionInterface;

readonly class PostService
{
    public function __construct(
        private ConnectionInterface $connection,
        private CacheInterface $cache,
    ) {}

    public function getPost(int $id): ?array
    {
        $cached = $this->cache->get("post.{$id}");

        if ($cached !== null) {
            return $cached;
        }

        $result = $this->connection->query(
            'SELECT * FROM posts WHERE id = ?',
            [$id],
        );

        return $result[0] ?? null;
    }
}
```

The container sees that `PostService` needs a `ConnectionInterface` and a `CacheInterface`, resolves them from the registered bindings, and passes them in.

## Bindings

Bindings tell the container which concrete class to use when an interface is requested. They're declared in `module.php`:

```php title="module.php"
<?php

declare(strict_types=1);

use Marko\Cache\Contracts\CacheInterface;
use Marko\Cache\File\Driver\FileCacheDriver;

return [
    'bindings' => [
        CacheInterface::class => FileCacheDriver::class,
    ],
];
```

Now whenever any class requests `CacheInterface`, the container creates a `FileCacheDriver`.

## Singletons

By default, the container creates a **new instance** every time a class is resolved. For classes that should be created once and reused (database connections, loggers, etc.), register them as singletons:

```php
return [
    'singletons' => [
        FileCacheDriver::class,
    ],
];
```

A singleton is shared under the name it is requested by. When consumers inject an interface, list the interface, not the class it is bound to:

```php
return [
    'bindings' => [
        CacheInterface::class => FileCacheDriver::class,
    ],
    'singletons' => [
        CacheInterface::class,
    ],
];
```

## Fallbacks

A `fallbacks` entry has the same shape as a `bindings` entry: an interface mapped to a class name or a closure. The difference is when it is used. The container uses a fallback only when no module binds the interface. Any binding replaces a fallback, whichever module it comes from and in whatever order the modules load.

| | `bindings` | `fallbacks` |
|---|---|---|
| Who uses it | The app, and a package that is the implementation of an interface | A package that only ships a backup |
| When it is used | Always, unless a module of higher priority binds the interface | Only when no module binds the interface |
| Two modules at the same priority | `BindingConflictException` | `BindingConflictException`, but only when no module binds the interface |
| Who wins | The higher priority: `app/`, then `modules/`, then `vendor/` | Any binding. Between fallbacks, the higher priority |

Ask yourself: am I choosing the implementation, or only providing a backup? If you are unsure, use `bindings`.

`marko/errors-simple` is a backup. It handles errors when nothing better is installed, and `marko/errors-advanced` is the better handler. So `errors-simple` declares a fallback:

```php title="packages/errors-simple/module.php"
<?php

declare(strict_types=1);

use Marko\Errors\Contracts\ErrorHandlerInterface;
use Marko\ErrorsSimple\SimpleErrorHandler;

return [
    'fallbacks' => [
        ErrorHandlerInterface::class => SimpleErrorHandler::class,
    ],
    // ...
];
```

`errors-advanced` binds the interface:

```php title="packages/errors-advanced/module.php"
<?php

declare(strict_types=1);

use Marko\Errors\Contracts\ErrorHandlerInterface;
use Marko\ErrorsAdvanced\AdvancedErrorHandler;

return [
    'bindings' => [
        ErrorHandlerInterface::class => AdvancedErrorHandler::class,
    ],
    // ...
];
```

With both installed, `ErrorHandlerInterface` resolves to `AdvancedErrorHandler`. With only `errors-simple`, it resolves to `SimpleErrorHandler`. `errors-simple` does not need to know about `errors-advanced`, and an app can bind the interface itself to replace both.

Two conflicts are possible, and each has a fix:

- **Two modules at the same priority declare a fallback for one interface, and no module binds it.** The container throws a `BindingConflictException` naming both modules. Bind the interface under `bindings` in an app module to choose one. Nothing is thrown when a binding, or a fallback of a higher priority, already outranks them.
- **Two modules at the same priority bind one interface.** The container throws a `BindingConflictException` naming both modules. Bind the interface in a module of higher priority (`app/` overrides `modules/` overrides `vendor/`), or remove one binding. If one of the two bindings is only a backup, the package that owns it should move it to `fallbacks`.

A map-style `singletons` entry (`CacheInterface::class => FileCacheDriver::class`) is a binding, so it replaces a fallback. A list-style entry (`CacheInterface::class`) only shares the interface, and it shares a fallback too, in whichever module the entry stands.

## Argument Substitution

Autowiring fills every constructor parameter from the container. Sometimes one parameter needs a different value: a setting read from config, a specific implementation, or an explicit `null`. The `arguments` key in `module.php` sets individual constructor arguments by parameter name, and every parameter you do not list still autowires.

Take a class with one parameter the container can fill on its own and one it cannot:

```php title="app/reports/src/ReportExporter.php"
<?php

declare(strict_types=1);

namespace App\Reports;

use Marko\Filesystem\Contracts\FilesystemInterface;

class ReportExporter
{
    public function __construct(
        private FilesystemInterface $filesystem,
        private string $outputDir,
    ) {}
}
```

`$filesystem` autowires, but nothing in the container says what `$outputDir` should be. Set it in the module's `module.php`:

```php title="app/reports/module.php"
<?php

declare(strict_types=1);

use App\Reports\ReportExporter;

return [
    'arguments' => [
        ReportExporter::class => [
            'outputDir' => '/var/exports',
        ],
    ],
];
```

Only `outputDir` is listed, so `$filesystem` still autowires.

### How a value is read

The container reads each value from the declared type of the parameter it is for:

| Parameter type | Value | Result |
|---|---|---|
| A class or interface | A class name string | The class is resolved through the container (so its own arguments and bindings apply) |
| A built-in type (`string`, `int`, `bool`, `array`, `float`) | A literal | Used as given |
| An enum | An enum case | Used as given |
| Any type | A closure | A factory called with the container, same as a closure binding; its return value is the argument |
| A nullable type | `null` | Passed as `null`, even for a class-typed parameter |

```php title="module.php"
<?php

declare(strict_types=1);

use Marko\DocsMarkdown\MarkdownRepository;
use Marko\ErrorsAdvanced\AdvancedErrorHandler;

return [
    'arguments' => [
        // Literal for a string parameter
        MarkdownRepository::class => [
            'docsPath' => __DIR__ . '/docs',
        ],
        // null stops the optional, class-typed parameter from being autowired
        AdvancedErrorHandler::class => [
            'prettyHtmlFormatter' => null,
        ],
    ],
];
```

`null` matters for optional class-typed parameters: the autowirer resolves them from the container even when they have a default, so an unbound `?SomeInterface $x = null` throws unless you list it as `null`.

Union, intersection, `mixed`, `object` and untyped parameters cannot be read from a type, so they require a closure. Object instances and variadic parameters are rejected in `arguments` (`make()` accepts objects, see below). A `Closure`-typed parameter receives whatever closure your factory returns.

### Closures for custom logic

When an argument takes more than a plain value to build, pass a closure. It receives the container and returns the argument. `Gate` from `marko/authorization` uses one for its guard. `guard` is a `Closure` parameter, so the entry returns a closure, and the Gate calls that closure at every check to get the guard named by the default guard in config:

```php title="module.php"
<?php

declare(strict_types=1);

use Marko\Authorization\Config\AuthorizationConfig;
use Marko\Authorization\Gate;
use Marko\Authentication\AuthManager;
use Marko\Authentication\Contracts\GuardInterface;
use Marko\Core\Container\ContainerInterface;

return [
    'arguments' => [
        Gate::class => [
            'guard' => fn (ContainerInterface $container): Closure => fn (): GuardInterface => $container
                ->get(AuthManager::class)
                ->guard($container->get(AuthorizationConfig::class)->defaultGuard()),
        ],
    ],
];
```

`Gate` takes a closure that returns the guard, a policy registry, a gate hook registry and an event dispatcher. Only `guard` needs custom logic, so it is the only entry; the other three autowire.

### Loud errors

Arguments are validated at the end of every boot, after the `boot` callbacks have run, and again when a class is resolved. A bad entry fails with a message, the offending class and parameter, and a suggestion. Nothing is silently ignored:

- **Unknown parameter**: the class has no constructor parameter with that name (`ArgumentException`)
- **Type mismatch**: the value does not fit the parameter's type, for example a string for an `int`, or a class that does not satisfy the declared type
- **Interface key**: arguments are keyed by concrete classes, never by an interface. Bind the interface to a class and key the class
- **Closure-bound class**: the class is bound to a closure, so its constructor never receives arguments (or the values passed to `make()`)
- **Rebound class**: `bindings` maps the class to another class, so it is never built and its arguments never apply
- **Ambiguous type**: the parameter's type is a union, intersection, `mixed`, `object` or untyped, so a non-closure value cannot be checked

### Overriding per argument

Arguments merge **per argument** across module priority: `vendor` < `modules` < `app`. An `app` module that sets one argument of a class overrides only that argument and leaves the ones a vendor module set.

```php title="app/web/module.php"
<?php

declare(strict_types=1);

use Marko\Translation\Translator;

return [
    'arguments' => [
        // Only fallbackLocale changes; the vendor module's 'locale' entry still applies
        Translator::class => [
            'fallbackLocale' => 'de',
        ],
    ],
];
```

If two modules at the **same priority** set the same argument of the same class, the container throws an `ArgumentConflictException` naming both modules, the same rule as binding and preference conflicts. A module of higher priority settles the conflict by setting the argument itself, whatever its `require` or `sequence`.

### Arguments and Preferences

When `#[Preference]` replaces class `A` with class `B`, `B` is built with `A`'s arguments, and `B`'s own arguments override them per argument. Every parameter name `A`'s arguments set must exist on `B`'s constructor, or boot fails.

A plain `extends` without a `#[Preference]` inherits nothing: `B` extends `A` is a different class, and its arguments are its own.

### Choosing between a binding, arguments and a closure

| Situation | Use |
|---|---|
| An interface maps to one implementation that autowires | A plain binding |
| Most parameters autowire; one or a few need a value | `arguments` |
| The construction has real branching or builds several objects | A closure binding |

Prefer a plain binding, then `arguments`, and reach for a closure binding only when the logic does not fit a per-parameter value.

Two behaviours to know:

- **A closure binding on a class takes over construction.** If a higher-priority module binds a class to a closure, that closure builds the class and the arguments set by lower-priority modules are set aside. They are set aside only while that closure is the class's binding: if an even higher-priority module binds the class to a class again, they apply once more. A closure binding of equal or lower priority than the arguments, or one made by `$container->bind()` in a boot callback, throws instead.
- **Known limit:** an interface bound to a closure that calls `new Foo(...)` itself bypasses `Foo`'s arguments, because the container never builds `Foo`. This is not detected. Bind the interface to the class (`GateInterface::class => Gate::class`) so the container builds it.

### Parameter names are public API

Once a class has `arguments` entries, its constructor parameter names are part of its public API: renaming `guard` to `defaultGuard` breaks every module that sets it, and boot fails with the unknown-parameter error. Treat a rename as a breaking change.

## Building Objects with Runtime Values

`arguments` hold one set of values per class, fixed when the app boots. Sometimes a factory only learns a value at runtime: a disk's config, a connection name, a password it just read. If the factory calls `new`, a `#[Preference]` or plugin on that class is ignored, because the container never builds it.

`Marko\Core\Container\ObjectFactoryInterface` fixes this. Its one method, `make()`, asks the container to build a new instance of a class with the values you pass, by constructor parameter name. Preferences, plugins and `arguments` apply as they do for `get()`. Inject it like any other service.

### Choosing between a binding, `make()` and `new`

| What you are building | How |
|---|---|
| A service: a driver, connection, formatter, guard, mailer, or anything else behind an interface, with values from config | Bind the class and set the values with `arguments`; a factory calls `$container->get()` |
| The same, with values known only at runtime | `ObjectFactoryInterface::make()` |
| A value: an entity, message, record, paginator, config object or exception | `new`. Preferences do not apply to values |
| Anything that must work when the container does not, such as an error handler's formatters | `new` |

### A factory example

```php title="app/reports/src/ExporterFactory.php"
<?php

declare(strict_types=1);

namespace App\Reports;

use Marko\Core\Container\ObjectFactoryInterface;

readonly class ExporterFactory
{
    public function __construct(
        private ObjectFactoryInterface $objectFactory,
    ) {}

    public function create(
        string $outputDir,
    ): ExporterInterface {
        return $this->objectFactory->make(ReportExporter::class, [
            'outputDir' => $outputDir,
        ]);
    }
}
```

This uses the `ReportExporter` from above, with an `ExporterInterface` added that it implements. Every call returns a new one. If a module replaces the class with a `#[Preference]`, the replacement is built. `$filesystem` is not passed, so it autowires.

Declare the interface as the return type, not the concrete class. When a plugin targets an interface of a class that cannot be extended, such as a final class, the result is a wrapper that implements the interface but is not an instance of the class, as with `get()`. See [plugin constraints](/docs/concepts/plugins/#constraints).

### How `make()` behaves

| Case | Behaviour |
|---|---|
| Preference on the class | Applied, including chains |
| Plugins on the class | Applied, as in `get()` |
| `arguments` configured for the class | Used; values passed to `make()` win |
| Parameters in neither | Autowired, or their default |
| Unknown parameter name | `ArgumentException`, as for `arguments` |
| Wrong type | `ArgumentException` |
| Class marked as a singleton | Still a new instance; the shared one is neither used nor replaced |
| Class bound to a closure | `ArgumentException`, always, also with no values: a closure may return a shared object, so a new instance cannot be promised |

Values reach only the requested class, never its dependencies. A dependency the container autowires for the new object is resolved as always, so a singleton stays shared.

An explicit `null` is a passed value. It wins over `arguments` and stops autowiring, so an optional class-typed parameter stays `null`.

### What a value may be

| Value | Result |
|---|---|
| A literal, array or `null` | Used as given when it fits the type |
| A string for a class-typed parameter | A class name, resolved through the container |
| A closure | A factory called with the container; its result is the argument |
| Any other object | Used as given when it satisfies the declared type, whatever kind of type that is; otherwise `ArgumentException` |

Two consequences:

- A closure is always called as a factory. To pass a closure to a `Closure` parameter, wrap it: `fn () => $closure`.
- A scalar or array for a union-typed parameter throws `ArgumentException`, because the type cannot say how to read it. Wrap the value in a closure. An object is fine for any type it satisfies.

Objects are accepted by `make()` only. The `arguments` entry in `module.php` still rejects them.

### Secrets

Marko hides the values from its own frames in stack traces. The constructor of the class you build is not Marko's frame, so a constructor that takes a secret must mark that parameter `#[SensitiveParameter]` itself:

```php
public function __construct(
    #[SensitiveParameter] private string $password,
) {}
```

## Why There Are No Virtual Types

Magento lets you declare a **virtual type**: a name in XML that stands for an existing class with different constructor arguments, and which you can then inject or bind as if it were a class. It is Magento's way to configure the same class two ways without writing a subclass.

Marko does not have them. A virtual type is a class that has no file: it cannot be type-hinted, grepped for, navigated to in an IDE, or analyzed by PHPStan, because it exists only as a string in configuration. That conflicts with the "explicit over implicit" principle.

Instead, use one of these:

- **A real subclass.** If you need a second configuration of a class, write the class. It has a name, a file, and a place in `module.php` bindings.
- **Arguments.** If you only need to change what a class receives, set `arguments` for it. The class stays the real class, and the change is visible in one `module.php` entry.

## Resolution Order

When the container resolves a dependency, it follows this priority:

1. **Shared instance** — a singleton already built for the requested name is returned as is
2. **Preference on the requested name** — a class-for-class replacement declared with `#[Preference]`, followed to the last replacement. Preferences are on classes, never on interfaces
3. **Binding** — registered under `bindings` in `module.php`. A closure binding ends the search: the container calls it
4. **Fallback** — registered under `fallbacks`. It is used only when no module binds the interface, and it is resolved like a binding
5. **Preference on the bound class** — when a binding or a fallback maps an interface to a class, that class's Preference is applied
6. **Building attribute**: when the class that is finally built has an attribute that implements `BuildsInstanceInterface`, the attribute builds it and the container shares the result
7. **Auto-resolution**: the container creates the class by resolving its constructor parameters

Whichever builds the class, parameters named in that class's `arguments` take the configured value and the rest autowire. Closure bindings build the class themselves, so `arguments` do not apply to them. The same goes for a class built by its attribute, such as a [typed config object](/docs/packages/config/#typed-config-objects): its values come from the attribute, so `arguments` for it and values passed to `make()` throw an `ArgumentException`. PHP does not inherit class attributes, so only an attribute on the class itself counts. See [`BuildsInstanceInterface`](/docs/packages/core/#buildsinstanceinterface).

Say `CacheInterface` is bound to `FileCache`, and a Preference replaces `FileCache` with `CustomFileCache`. Requesting `CacheInterface` builds `CustomFileCache`. If the replacement has its own closure binding, the container calls that closure. A class binding on the replacement is not followed.

A closure cannot get a Preference applied to an object it builds with `new`. An object it builds with `$container->get(Other::class)` does get it.

Shared instances are keyed by the requested name. An interface and the class it is bound to are separate instances.

### Auto-Resolution Example

If you request a concrete class with no special bindings, the container just builds it:

```php title="app/blog/src/Controller/PostController.php"
<?php

declare(strict_types=1);

namespace App\Blog\Controller;

use App\Blog\Service\PostService;

// No binding needed — container sees the constructor and resolves dependencies
readonly class PostController
{
    public function __construct(
        private PostService $postService,
    ) {}
}
```

The container resolves `PostService`, which triggers resolution of its dependencies, and so on recursively.

## What Won't Auto-Resolve

The container cannot auto-resolve:

- **Interfaces** without a binding or a fallback (throws a clear error telling you to add a binding)
- **Scalar parameters** (`string`, `int`, etc.) without defaults. Give them a value with [`arguments`](#argument-substitution)
- **Union types** or `mixed` without a binding. A closure in `arguments` can supply them

One case looks like a class-typed parameter but is not resolved: an enum, or a parameter whose class has only a non-public constructor, such as PHP 8.6's `Time\Duration`, which you build with `Duration::fromSeconds()`. The container cannot instantiate it, so when the parameter has a default and nothing is bound or preferred for that class, it takes the default. An enum with no default and no instance or binding, an unbound interface and an abstract class still fail loudly.

In all cases, Marko throws a loud, helpful error explaining exactly what's missing and how to fix it.

## Overriding another module's bindings

A package that only provides a backup for an interface declares it under [`fallbacks`](#fallbacks). Any binding replaces it, so no override is needed.

Sometimes a module needs to replace a real binding that a different module — often a vendor package — has already registered. The static `bindings` key cannot do this: the `BindingRegistry` throws a `BindingConflictException` when two same-priority modules attempt to bind the same interface, protecting against accidental conflicts.

Modules register highest priority first (`app/`, then `modules/`, then `vendor/`). So when two packages bind the same interface, a module of higher priority settles the conflict by binding the interface itself, whatever its `require` or `sequence`. Two modules of the same priority with nothing above them still throw.

A package that needs to override another package of the same priority has two routes:

- **A Preference on the bound class.** Put `#[Preference(replaces: TheBoundClass::class)]` on your class. It does not work when the other package binds the interface to a closure that builds the object itself.
- **A `boot` callback.** Boot callbacks run after **all** static bindings are registered and call `$container->bind()` directly, which intentionally allows rebinding. Your module must load after the other package.

The owner of the other binding can also move it to `fallbacks`, so that any binding replaces it.

The example below is from a third-party `acme/database-cockroachdb` package overriding a binding owned by `marko/database-pgsql` — variant packages live under their own vendor namespace (the `marko/` namespace is reserved for core Marko packages):

```php title="module.php"
<?php

declare(strict_types=1);

use Acme\Database\CockroachDb\Diff\CockroachDbGenerator;
use Marko\Core\Container\ContainerInterface;
use Marko\Database\Diff\SqlGeneratorInterface;

return [
    'boot' => function (ContainerInterface $container): void {
        $container->bind(SqlGeneratorInterface::class, CockroachDbGenerator::class);
    },
];
```

Type-hint `ContainerInterface`, which is the application's container.

Because this is an explicit call inside your own `module.php`, the intent is clear and visible — there is no hidden conflict.

### Override timing and load order

Boot callbacks run in module sequence order. A variant module that `require`s its parent in `composer.json` automatically boots after it — no extra configuration needed. Use `sequence.after` only when there is no `require` relationship:

```php title="module.php"
<?php

declare(strict_types=1);

use Acme\Database\CockroachDb\Diff\CockroachDbGenerator;
use Marko\Core\Container\ContainerInterface;
use Marko\Database\Diff\SqlGeneratorInterface;

return [
    'sequence' => [
        'after' => ['marko/database-pgsql'],
    ],
    'boot' => function (ContainerInterface $container): void {
        $container->bind(SqlGeneratorInterface::class, CockroachDbGenerator::class);
    },
];
```

For most sibling driver packages the `composer.json` `require` is sufficient — Marko derives the boot order from it automatically.

### Singleton caveat

If the interface being overridden is also listed in the parent module's `singletons` key **and** a request resolves it before the variant's boot callback runs, the container caches that first instance. Subsequent `bind()` calls will not replace the already-cached instance. The override pattern is safe whenever the interface is not a singleton, or when nothing resolves it before boot completes.

If you need to override a singleton binding, ensure nothing resolves the interface during the registration phase (before boot runs), or use `$container->instance()` to replace the cached object directly.

For the full database-specific application of this pattern — including dialect, schema, and query-builder interfaces — see [Database Package](/docs/packages/database/).

## Next Steps

- [Preferences](/docs/concepts/preferences/) — replace classes across modules
- [Plugins](/docs/concepts/plugins/) — intercept method calls
- [Modularity](/docs/concepts/modularity/) — how modules provide bindings
- [Core Package](/docs/packages/core/) — API reference for the DI container
