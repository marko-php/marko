---
title: Introduction
description: What is Marko and why should you use it?
---

<iframe style="width: 100%; aspect-ratio: 16 / 9; border: 0; margin-top: -1.5rem;" data-no-scanlines data-no-captions src="https://www.youtube-nocookie.com/embed/P_1TtSBQ2vo?rel=0&iv_load_policy=3&cc_load_policy=0&enablejsapi=1" title="Introducing Marko: The Truly Modular PHP Framework" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share" referrerpolicy="strict-origin-when-cross-origin" allowfullscreen loading="lazy"></iframe>

Marko is the modular PHP framework. Everything is a module: your code, the modules you buy or install, and the framework itself. Any module can be changed from another module, without touching the original code.

It's made for applications that many people build together: a store with a payment module, a shipping module, and a theme from three different vendors. That is the world of Magento, Drupal, and WordPress. Marko gives you that kind of application without the kitchen sink: you install only the parts you need.

## Components Are Not Modules

A **component** is a library. Your code calls it. Symfony's components are excellent, but a pile of them doesn't say how one finished feature changes another.

A **module** is a finished feature: its routes, entities, templates, config, and commands in one folder. In Marko, every part of a module can be replaced or changed by a part in another module. The author doesn't have to plan for it, and it works on the framework's own modules in exactly the same way.

So when a third-party module you bought needs one step to work differently, you don't look for a hook or fork the package. You write a small module that changes that one method, and you can still update the original.

## Core Principles

Marko is built on four core principles:

1. **Pragmatically opinionated** — Marko has opinions, and the docs always show the recommended way. Nothing is locked, though: you get sharp knives, so when your project needs something else, you can do it.
2. **True modularity** — Interface and implementation are split. Clean boundaries between packages. Everything is a module.
3. **Explicit over implicit** — No magic methods, no hidden conventions. Everything is discoverable and type-safe.
4. **Loud errors** — No silent failures. Every error tells you what went wrong, gives you context, and suggests a fix.

## Where the Ideas Come From

In one line: Magento's extensibility, with Laravel's developer experience.

From **Magento**, Marko takes the extensibility primitives: Preferences (class replacement), Plugins (method interception), Events & Observers, and a layered module system. Coming from Magento? [Coming From Magento](/docs/guides/coming-from-magento/) maps each Magento concept to its Marko equivalent.

From **Laravel**, Marko takes the developer experience: clean APIs, sensible defaults, Composer-native package management, and attribute-based routing. Coming from Laravel? [Coming From Laravel](/docs/guides/coming-from-laravel/) maps each Laravel feature to its Marko equivalent.

From **neither**, Marko adds loud errors — a philosophy that every failure should help you fix it.

## How Modules Work

Everything in Marko is a module. A module is any Composer package with `"extra": { "marko": { "module": true } }` in its `composer.json`.

Modules live in three locations, resolved in priority order:

| Location | Purpose | Priority |
|---|---|---|
| `app/` | Your application customizations | Highest |
| `modules/` | Manually installed third-party modules | Medium |
| `vendor/` | Composer-installed packages | Lowest |

Higher-priority modules can override lower ones using Preferences, Plugins, and configuration merging.

## Package Architecture

Marko splits features into **interface packages** and **implementation packages**:

```
marko/cache          → CacheInterface, CacheItemInterface (contracts)
marko/cache-file     → FileCacheDriver (file-based implementation)
marko/cache-redis    → RedisCacheDriver (Redis implementation)
```

You code against the interface. To swap implementations, install a different driver package. Your own code does not change.

## What's Next?

- [Install Marko](/docs/getting-started/installation/) and create your first project
- [Browse all packages](/docs/packages/)
- [Understand the project structure](/docs/getting-started/project-structure/)
- [Learn about modularity](/docs/concepts/modularity/) — the foundation of everything in Marko
- [Coming from Magento?](/docs/guides/coming-from-magento/) — see how each Magento concept maps to Marko
- [Coming from Laravel?](/docs/guides/coming-from-laravel/) — see how each Laravel feature maps to Marko
