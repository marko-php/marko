---
title: Upgrading
description: Move an existing Marko application to a newer release, with an AI agent or by hand.
---

Each minor release from 0.15 on has its own page of upgrade notes. A patch release needs only the Composer update. All `marko/*` packages share one version number, so upgrade them together. While Marko is in `0.x`, a new minor version can contain breaking changes. [Versioning and Compatibility](/docs/guides/compatibility/) says what stays stable from 1.0.0 on.

## With an AI Agent

If your app has the [AI tooling](/docs/ai-assisted-development/), tell your agent:

```text
Upgrade my site to the latest version of Marko
```

It reads the notes, checks your app, and shows you a summary before it changes anything. See [Upgrading with an Agent](/docs/ai-assisted-development/upgrading/).

If your version is 0.18 or older, or your app does not have the tooling, paste this instead:

```text
Upgrade this Marko site to the latest version. Read this file first, and follow it step by step:
https://raw.githubusercontent.com/marko-php/marko/develop/packages/claude-plugins/plugins/marko-skills/skills/upgrade-marko/SKILL.md
```

## By Hand

1. Find your version with `composer show marko/core`.
2. Read the page of every minor release after it, oldest first. For releases before 0.15, read the [release notes](https://github.com/marko-php/marko/releases). To skip a release, update straight to the newest one, but work through all the pages in between. Where two of them name the same setting, the newer one applies.
3. Do what a page tells you to do before you upgrade.
4. Before a release with breaking changes, read `storage/deprecations.log`. This [deprecation log](/docs/packages/errors-simple/#deprecation-log) lists the deprecations your app triggered, but it only knows about code that ran, so a missing file proves nothing.
5. If the constraints in your `composer.json` files name a version, change them for all `marko/*` packages. Then update:

   ```bash
   composer update "marko/*" --with-all-dependencies
   ```

6. Change your code as the pages describe, boot the app, and run your tests.

## Release Notes for Each Version

| Upgrade | In short |
|---|---|
| [From 0.18 to 0.19](/docs/guides/upgrading/0-19/) | Plugins are ordered by lists instead of `sortOrder`, and all plugins of an object run |
| [From 0.17 to 0.18](/docs/guides/upgrading/0-18/) | JSON holds more than before, many config classes have properties, and more mistakes stop the boot |
| [From 0.16 to 0.17](/docs/guides/upgrading/0-17/) | PHP 8.6 and its new types, and many silent mistakes are errors now |
| [From 0.15 to 0.16](/docs/guides/upgrading/0-16/) | PHP 8.5.13, and stricter, safer defaults |
| [From 0.14 to 0.15](/docs/guides/upgrading/0-15/) | Few changes: PostgreSQL migrations run in a transaction, and workers reset shared services |

## Related Links

- [Release notes](https://github.com/marko-php/marko/releases)
- [Installation](/docs/getting-started/installation/)
