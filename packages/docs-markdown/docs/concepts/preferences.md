---
title: Preferences
description: Replace any concrete class globally without modifying vendor code.
---

Preferences are Marko's mechanism for replacing one concrete class with another globally. They're the clean way to say "whenever the system creates X, give it my version instead."

The rule is: **bind interfaces, prefer classes.** [Bindings](/docs/concepts/dependency-injection/) map an interface to an implementation. Preferences swap **class for class**. A `#[Preference]` whose `replaces` names an interface is an error.

## How Preferences Work

Use the `#[Preference]` attribute on your replacement class to declare what it replaces:

```php title="app/blog/src/Controller/CustomPostController.php"
<?php

declare(strict_types=1);

namespace App\Blog\Controller;

use Acme\Blog\Controller\PostController;
use Marko\Core\Attributes\Preference;

#[Preference(replaces: PostController::class)]
class CustomPostController extends PostController
{
    // Override specific methods as needed
}
```

Now everywhere the system would create `PostController`, it creates `CustomPostController` instead. No configuration files, no binding overrides — the attribute declares the intent right on the class.

When you override a routed action, repeat any parameter attribute such as `#[CurrentUser]` or `#[BindEntity]` on your parameter. PHP does not inherit it, and route discovery throws a `RouteException` if it is missing. See [Overriding Vendor Routes](/docs/packages/routing/#overriding-vendor-routes).

## When to Use Preferences

Preferences are the right tool when you want to **replace a concrete class**:

- Replace a vendor controller with your own
- Swap a service class for a custom implementation
- Override a model with extended behavior

## When to Use Bindings Instead

If you're swapping which implementation an **interface** resolves to, use a binding in `module.php`:

```php title="app/my-app/module.php"
<?php

declare(strict_types=1);

use Marko\Cache\Contracts\CacheInterface;
use Marko\Cache\Redis\Driver\RedisCacheDriver;

return [
    'bindings' => [
        CacheInterface::class => RedisCacheDriver::class,
    ],
];
```

A package that only ships a backup implementation for an interface declares it under [`fallbacks`](/docs/concepts/dependency-injection/#fallbacks), and any binding replaces it.

## A Preference on an Interface Is an Error

Marko checks every `#[Preference]` when it discovers modules. If `replaces` names an interface, boot fails with a `PreferenceConflictException`:

```text
Class 'App\Cache\MyCacheDriver' in module 'app/cache' has a #[Preference] that replaces the interface 'Marko\Cache\Contracts\CacheInterface'. Interfaces are bound, not replaced
```

The fix is to remove the attribute and add the interface to `bindings` in the module's `module.php`:

```php title="app/cache/module.php"
<?php

declare(strict_types=1);

use App\Cache\Driver\MyCacheDriver;
use Marko\Cache\Contracts\CacheInterface;

return [
    'bindings' => [
        CacheInterface::class => MyCacheDriver::class,
    ],
];
```

`marko discovery:cache` fails with the same error. To replace the class that another module binds to the interface, name that class in `replaces`.

## A Preference on a Missing Class Is an Error

If `replaces` names a class that does not exist, boot and `marko discovery:cache` fail with a `PreferenceConflictException`. The class must be autoloadable, so check the spelling and the `use` line.

The Preference is skipped instead when the module lists the package of that class under `suggest` in its `composer.json` and the package is not installed, or when the replaced class was [skipped itself](/docs/packages/core/#skipped-files). `discovery:cache` lists the skipped Preference. A class of a disabled module is fine. A name with a leading backslash is the same class.

## Preferences vs Plugins vs Bindings

| Use Case | Tool |
|---|---|
| Replace a concrete class globally | **Preference** (`#[Preference]` attribute) |
| Swap an interface's implementation | **Binding** (`module.php` bindings) |
| Modify input/output of a specific method | **[Plugin](/docs/concepts/plugins/)** |
| React to something happening | **[Observer](/docs/concepts/events/)** |

Preferences and bindings are coarse-grained (whole class replacement). Plugins are fine-grained (method-level interception). Use the right tool for the scope of your change.

## Preferences and Bindings

A Preference also applies when the class is injected through an interface bound to it, whether the interface is bound under `bindings` or `fallbacks`. Say `CacheInterface` is bound to `FileCache`, and `CustomFileCache` has `#[Preference(replaces: FileCache::class)]`. Requesting `CacheInterface` builds `CustomFileCache`. Chains are followed to the last replacement.

A closure binding builds the object itself, so a Preference cannot apply to an object the closure builds with `new`. An object the closure gets with `$container->get(FileCache::class)` does get the Preference. If the replacement has its own closure binding, the container uses it. A class binding on the replacement is not followed.

Preferences apply to services the container builds, not to values created with `new`. A factory that needs a runtime value for a service should ask the container with `ObjectFactoryInterface::make()`, so the Preference applies. See [Building Objects with Runtime Values](/docs/concepts/dependency-injection/#building-objects-with-runtime-values).

## Arguments Are Inherited

When a Preference replaces a class, the replacement is built with the replaced class's [`arguments`](/docs/concepts/dependency-injection/#argument-substitution). The replacement's own `arguments` override them per argument. Every parameter name the replaced class's arguments set must exist on the replacement's constructor, or boot fails with an `ArgumentException`.

This applies only to Preferences. A subclass that merely `extends` a class, with no `#[Preference]`, inherits none of its parent's arguments.

## Attributes Are Not Inherited

PHP does not inherit class attributes, so a replacement does not get the attribute of the class it replaces. For a class marked `#[ConfigSection]`, the replacement repeats the attribute, or the container would try to autowire a constructor that only config can fill and boot stops. See [Replacing a section class](/docs/packages/config/#replacing-a-section-class).

## Preference Chains

Preferences can chain. If module A prefers `PostController` → `CustomPostController`, and module B prefers `CustomPostController` → `AdvancedPostController`, the container follows the chain to the final replacement.

## Conflict Handling

Marko enforces explicit, deterministic Preference resolution — no silent "last one wins" behavior.

**Same-priority conflict:** If two modules at the same priority level (e.g., two `vendor/` packages) both define a Preference for the same class, Marko throws a `PreferenceConflictException` naming both modules. You must resolve the conflict by moving one Preference to a higher-priority module or removing the duplicate. A Preference in a higher-priority module, such as your `app/` module, settles a conflict between two packages. The result does not depend on load order and is the same on a cached boot. `marko discovery:cache` fails while a Preference conflict remains.

**Different priorities:** Higher-priority modules override lower ones silently, as designed. `app/` beats `modules/` beats `vendor/`. This is the intended mechanism for customization.

This matches how [binding conflicts](/docs/concepts/dependency-injection/) work — same rules, same loud errors.

## Rules

1. **Preferences replace classes**, not interfaces. A Preference on an interface throws a `PreferenceConflictException`. To choose an implementation for an interface, use `bindings`.
2. **Higher-priority modules win.** `app/` beats `modules/` beats `vendor/`.
3. **Same-priority conflicts are errors.** Two vendor packages can't both prefer the same class.

## Next Steps

- [Plugins](/docs/concepts/plugins/) — for method-level modifications
- [Events & Observers](/docs/concepts/events/) — for reactive behavior
- [Dependency Injection](/docs/concepts/dependency-injection/) — how bindings and the container work
- [Core Package](/docs/packages/core/) — API reference for Preferences
