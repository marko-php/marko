---
title: Versioning and Compatibility
description: What a Marko version number promises, what can change in each kind of release, and how things are deprecated.
---

Marko lets one module change another through [Preferences](/docs/concepts/preferences/) and [plugins](/docs/concepts/plugins/), so far more of its code is something you can build on than in most frameworks. This page says what you can rely on from version 1.0.0 on. Before 1.0.0, a `0.x` release can contain breaking changes, and the [upgrade notes](/docs/guides/upgrading/) list them.

## Version Numbers

A version reads `BREAKING.FEATURE.FIX`:

| Release | Example | What it contains |
|---|---|---|
| Fix | `1.2.3` to `1.2.4` | Bug fixes only |
| Feature | `1.2.4` to `1.3.0` | New features, nothing in your app has to change |
| Breaking | `1.3.0` to `2.0.0` | Changes that can require changes in your app |

- All `marko/*` packages share one version number and are released together.
- There is at most one breaking release a year. Feature and fix releases ship whenever they are ready.
- Every breaking release has a page of [upgrade notes](/docs/guides/upgrading/) that lists each change and what to do about it.

## What the Promise Covers

Between two breaking releases, these keep working as they are:

- **Classes and interfaces** in the `src` directory of every package: their names, and their public and protected methods, properties, and constants. Protected members are covered because a Preference extends the class.
- **Method signatures:** parameter names, order, types, and return types. Marko does not rename a parameter of its own between breaking releases. A Preference or a driver from another package may still name its parameters differently, so pass arguments by position when the object can be replaced.
- **Attributes** and their parameters.
- **`module.php` keys** and what they mean.
- **Config keys,** their types, and their default values.
- **CLI commands:** their names, arguments, and options.
- **Events:** their class names and public properties, and the point at which each is dispatched.
- **Exceptions:** the class that is thrown for a given failure.
- **Templates:** their names, and the data and functions they receive.
- **Database tables** that Marko's packages create: their names and columns.
- **Order and precedence:** which Preference wins, the order plugins run in, the order modules load in, and which template overrides which.
- **Stored data:** what one release writes, the next can read. This holds for queued jobs, sessions, cache entries, and encrypted values, so an upgrade does not force you to empty them.
- **Output formats:** the JSON that Marko's own classes produce, and how `.env` files are read.
- **Testing tools:** the fakes and expectations of `marko/testing`.
- **Behavior:** what a public or protected method does, whether the documentation describes it or not. You may have read the code and built a plugin on it, so it counts.

A mistake that Marko accepts without complaint today is covered too. Turning it into an error would stop an app that used to boot. A feature release can start reporting it as a [deprecation](#deprecations), and only a breaking release turns it into an error.

## What Can Change in a Feature Release

A feature release only adds. It can contain:

- New packages, classes, interfaces, attributes, events, and commands.
- New public or protected methods on a class. If a class of yours extends it and already has a method of that name, rename yours.
- New optional parameters at the end of a constructor.
- New optional parameters on an attribute.
- New config keys whose default keeps today's behavior.
- New options on a CLI command.

Two kinds of additions look harmless but are breaking, so they wait for a breaking release:

- **A new parameter on an existing method, even an optional one.** A Preference that overrides the method no longer matches its signature, and a before plugin that returns the arguments returns too few.
- **A new method on an existing interface.** Every class that implements the interface would have to add it.

### When a Method Has to Change

Marko does not wait for a breaking release to improve an API. It ships the improvement next to what exists:

1. A feature release adds a new method or class that does the job the better way.
2. The same release deprecates the old one, which keeps working.
3. The next breaking release removes it.

You get the improvement right away, and your code and the modules you install keep working until you move.

### New Methods on an Interface

When an interface needs a new method between two breaking releases, the method goes into a small interface of its own:

- Each such interface holds one capability.
- The base package checks once whether an implementation has the capability, so your code does not have to.
- The next breaking release folds it into the main interface.

An implementation of yours keeps working without the new interface, and gains the capability once it implements it.

### Query Builders

`QueryBuilderInterface` is the one exception: it can gain methods in a feature release. A custom query builder must extend `SqlQueryBuilder` instead of implementing the interface from scratch, so that it inherits each new method.

## What the Promise Does Not Cover

- Anything marked `@internal`. Marko uses this sparingly, because extensibility comes first.
- Private methods, properties, and constants.
- Code that Marko generates, such as plugin interceptors and cache files, and the format of those files.
- The wording of exception messages, log messages, and CLI output. Output in a machine-readable format, such as JSON, is covered.
- Bugs. A bug is behavior that contradicts the documentation, or a method that fails where its signature and docblock say it works. A fix release corrects it, and the release notes say what changed.
- Code in a package's `tests` directory.

Security comes before this promise. A fix for a security problem can break compatibility in any release when there is no other way to close it, and the release notes say so.

## Deprecations

Nothing covered by the promise is removed without warning:

1. Any release can deprecate something. It names the replacement, and the deprecated thing keeps working.
2. The next breaking release can remove it. Its upgrade notes list everything that was removed.

There is no minimum time between the two: what is deprecated today can be gone in the next breaking release.

### Finding What Your App Uses

A deprecation is easy to miss, so Marko writes each one your app triggers to `storage/deprecations.log`, once, in every environment. The file lists the deprecated things your app really uses, with the file and line that used each:

```text
[2027-05-04T09:12:44+00:00] Method App\Shop\PriceFormatter::format() is deprecated in app/shop/src/CartSummary.php:41
```

- Read it before you upgrade to a breaking release. The [upgrade assistant](/docs/ai-assisted-development/upgrading/) reads it for you.
- It only records code that ran. A path your app rarely takes may be missing, so check the upgrade notes as well.
- A deprecation that the `error_reporting` setting hides is still recorded, because a production `php.ini` hides them all. One that code suppresses with `@` is not.
- To send deprecations somewhere else, bind your own `DeprecationLogInterface`. See the [deprecation log](/docs/packages/errors-simple/#deprecation-log).

## Requirements

The minimum PHP version, and the major versions of the libraries Marko depends on, only go up in a breaking release.
