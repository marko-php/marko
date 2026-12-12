---
title: marko/admin-panel-twig
description: Twig templates for marko/admin-panel — provides the login, dashboard, layout, and partial views rendered by the Twig engine.
---

Twig templates for `marko/admin-panel` --- provides the login, dashboard, layout, and partial views rendered by the Twig engine. Installing this package is all that is needed to supply admin panel templates when using `marko/view-twig`; no additional configuration is required.

## Installation

```bash
composer require marko/admin-panel-twig
```

Requires [`marko/admin-panel`](/docs/packages/admin-panel/) and [`marko/view-twig`](/docs/packages/view-twig/).

## Usage

Install the package alongside `marko/admin-panel` and `marko/view-twig`:

```bash
composer require marko/admin-panel marko/admin-panel-twig marko/view-twig
```

Templates are discovered automatically via the `extra.marko.templates_for` declaration in the package's `composer.json`. The `admin-panel::` template namespace resolves to the views in this package --- for example, `admin-panel::dashboard/index` renders `resources/views/dashboard/index.twig`.

### Provided Templates

| Template name | File |
|---|---|
| `admin-panel::auth/login` | `resources/views/auth/login.twig` |
| `admin-panel::layout/base` | `resources/views/layout/base.twig` |
| `admin-panel::dashboard/index` | `resources/views/dashboard/index.twig` |
| `admin-panel::partials/sidebar` | `resources/views/partials/sidebar.twig` |
| `admin-panel::partials/flash` | `resources/views/partials/flash.twig` |

### Overriding Templates

Override any template from a module that supplies templates for the panel: either name it `admin-panel` (such as `app/admin-panel`), or set `"templates_for": "marko/admin-panel"` under `extra.marko` in its `composer.json`. Place a file with the same path under its `resources/views/` directory:

```
app/admin-panel/
  composer.json          # "name": "app/admin-panel", "extra": {"marko": {"module": true}}
  resources/
    views/
      dashboard/
        index.twig       # Overrides the default dashboard
```

Both ways are searched by the [template search order](/docs/packages/view/#template-search-order). To extend the original instead of replacing it, name this package: `{% extends 'marko/admin-panel-twig::layout/base' %}`. `admin-panel::layout/base` would extend the override itself.

## Related Packages

- [`marko/admin-panel`](/docs/packages/admin-panel/) --- admin panel logic and routes
- [`marko/admin-panel-latte`](/docs/packages/admin-panel-latte/) --- Latte template alternative
- [`marko/view-twig`](/docs/packages/view-twig/) --- Twig rendering engine
