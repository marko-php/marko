---
title: marko/vite
description: Vite integration for the Marko Framework — asset manifest resolution and dev-server detection for production builds and HMR.
---

Vite integration for the Marko Framework. Resolves the [Vite](https://vitejs.dev/) build manifest in production and emits dev-server tags during development, with React Fast Refresh support detected from entry filenames.

## Installation

```bash
composer require marko/vite
```

To use the `vite()`, `vite_asset()` and `vite_preload()` template functions, also install [`marko/view`](/docs/packages/view/) and an engine, such as [`marko/view-latte`](/docs/packages/view-latte/) or [`marko/view-twig`](/docs/packages/view-twig/):

```bash
composer require marko/view marko/view-latte
```

`marko/view` is optional. An app without it, such as an Inertia app, works unchanged: the module lists `marko/view` under `suggest`, so [discovery](/docs/packages/core/#skipped-files) skips the class that adds these functions.

## Configuration

Configure via `config/vite.php`:

```php title="config/vite.php"
<?php

declare(strict_types=1);

use Marko\Config\Env;
use Marko\Core\Environment\AppEnvironment;

return [
    'entry' => Env::string('VITE_ENTRY', ''),
    'build_directory' => 'build',
    'manifest_filename' => '.vite/manifest.json',
    'dev_server_url' => Env::string('VITE_DEV_SERVER_URL', ''),
    'dev_server_stylesheets' => [],
    'use_dev_server' => Env::bool('VITE_USE_DEV_SERVER', new AppEnvironment()->isDevelopment()),
];
```

| Key | Purpose |
| --- | --- |
| `entry` | Default entry point relative to your project root (e.g. `app/web/resources/js/app.js`). Required when `vite()`, `tags()` or `headTags()` gets no entry. |
| `build_directory` | Subdirectory under `public/` where Vite writes built assets. Defaults to `build`. |
| `manifest_filename` | Manifest path relative to `public/{build_directory}/`. Defaults to `.vite/manifest.json`. |
| `dev_server_url` | URL of the running Vite dev server. Required when `use_dev_server` is true. |
| `dev_server_stylesheets` | Stylesheets served directly by Vite during dev (e.g. Tailwind entrypoints). |
| `use_dev_server` | When true, emit dev-server tags. When false, read the production manifest. Defaults to on in a development environment (`development`, `dev` or `local`, from `MARKO_ENV` and then `APP_ENV`) and off otherwise, also when neither is set. `VITE_USE_DEV_SERVER` overrides it. |

## Usage

### In templates

With [`marko/view`](/docs/packages/view/) and an engine installed, three template functions are available in every engine:

| Function | Output |
| --- | --- |
| `vite(entries...)` | The `<script>` and `<link>` tags of one or more entries. With no arguments, it uses `vite.entry`. |
| `vite_asset(path)` | The URL of one built file, such as an image or a font. |
| `vite_preload(path, as)` | A `<link rel="preload">` tag for one built file. It adds `crossorigin` when `as` is `font`. |

Paths are relative to the Vite root, the same as entries. In a layout head with Latte:

```latte title="resources/views/layout.latte"
<head>
    {vite('resources/js/app.js', 'resources/js/admin.js')}
    {vite_preload('resources/fonts/inter.woff2', 'font')}
</head>
<body>
    <img src={vite_asset('resources/images/logo.svg')} alt="Company logo">
</body>
```

The same layout with Twig:

```twig title="resources/views/layout.twig"
<head>
    {{ vite('resources/js/app.js', 'resources/js/admin.js') }}
    {{ vite_preload('resources/fonts/inter.woff2', 'font') }}
</head>
<body>
    <img src="{{ vite_asset('resources/images/logo.svg') }}" alt="Company logo">
</body>
```

`vite()` and `vite_preload()` print their tags unescaped. Their attribute values are already escaped. `vite_asset()` returns a plain URL, so the engine escapes it like any other value.

When you pass several entries, nothing is repeated. The dev client, the dev stylesheets and the React preamble appear once in development. A shared stylesheet or chunk appears once in production.

The names `vite`, `vite_asset` and `vite_preload` are taken by `Marko\Vite\View\ViteFunctionProvider`. If your app registers its own function with one of these names, the [view package](/docs/packages/view/#template-functions) throws a `ViewProviderException` naming both classes. Remove your function, or replace the Marko provider with a [Preference](/docs/packages/core/).

### Assets that only templates use

Vite writes a manifest key for a file only when the file is a build input or is imported from one. An image or a font that only a template refers to has no key, so `vite_asset()` cannot find it. Import such files from an entry with `import.meta.glob`. The path is relative to the JS file:

```js title="resources/js/app.js"
import.meta.glob(['../images/**', '../fonts/**'], { eager: true });
```

Keep `eager: true`. Without it, Vite 8 drops the call when nothing uses its result, and the files get no key.

Vite inlines a file smaller than `build.assetsInlineLimit` (4 KB by default) and gives it no key. For files that you look up with `vite_asset()`, set the limit to `0`, or to a function that returns `false` for those files:

```js title="vite.config.js"
export default {
    build: {
        manifest: true,
        outDir: 'public/build',
        assetsInlineLimit: 0,
    },
};
```

In development, the dev server answers an unknown path with a 404, so a wrong path cannot be detected. In production, an unknown path throws a `ViteManifestException`.

### In PHP

Inject `Vite` when you build HTML in PHP. `tags()` takes any number of entries, and `headTags()` still works for a single entry:

```php title="app/web/src/Controller/LayoutController.php"
<?php

declare(strict_types=1);

namespace App\Web\Controller;

use Marko\Vite\Vite;

readonly class LayoutController
{
    public function __construct(
        private Vite $vite,
    ) {}

    public function head(): string
    {
        return $this->vite->tags(
            'app/web/resources/js/app.js',
            'app/web/resources/js/admin.js',
        );
    }

    public function logoUrl(): string
    {
        return htmlspecialchars(
            $this->vite->asset('app/web/resources/images/logo.svg'),
            ENT_QUOTES,
        );
    }
}
```

With no argument, `tags()` and `headTags()` use the value of `vite.entry`. `Vite::asset()` returns a plain URL, so escape it when you put it into HTML. `preload()` escapes its own attribute values.

### Development mode

When `vite.use_dev_server` is `true`, `vite()` and `tags()` emit dev-server tags. `asset()` returns the dev server URL of the file, such as `http://localhost:5173/app/web/resources/images/logo.svg`.

```html
<link rel="stylesheet" href="http://localhost:5173/app/web/resources/css/app.css">
<script type="module" src="http://localhost:5173/@vite/client"></script>
<script type="module" src="http://localhost:5173/app/web/resources/js/app.js"></script>
```

If the entry filename ends in `.jsx` or `.tsx`, a [React Fast Refresh](https://github.com/facebook/react/tree/main/packages/react-refresh) preamble is automatically injected before the entry script.

### Production mode

When `use_dev_server` is `false`, `vite()` and `tags()` read `public/{build_directory}/{manifest_filename}`. Vite writes that file only when your `vite.config.js` sets `build.manifest` to `true`, and `build.outDir` must point at `public/build`. They then emit hashed asset tags:

```html
<link rel="stylesheet" href="/build/assets/app.456.css">
<script type="module" src="/build/assets/app.123.js"></script>
<link rel="modulepreload" href="/build/assets/shared.789.js">
```

Imported chunks are walked recursively — their CSS files and JS modules are emitted as `<link rel="stylesheet">` and `<link rel="modulepreload">` respectively, so HTTP/2 push and module preloading work correctly.

`asset()` and `vite_asset()` return the hashed URL from the manifest, for example `/build/assets/logo.abc123.svg`.

## Errors

Following Marko's loud-errors principle, configuration and manifest issues throw rather than silently degrade.

`Marko\Vite\Exceptions\ViteConfigurationException` is thrown when:

- `vite.entry` is empty and no entry argument is passed to `vite()`, `tags()` or `headTags()`.
- `vite.dev_server_url` is empty and `use_dev_server` is true.
- A required config key is missing or has the wrong type.

`Marko\Vite\Exceptions\ViteManifestException` is thrown in production mode when:

- The manifest file does not exist (run `npm run build`).
- The manifest cannot be read or is not valid JSON.
- The configured entry, or the path passed to `asset()` or `preload()`, is not present in the manifest. See [assets that only templates use](#assets-that-only-templates-use).
- The entry's `file` field is missing or empty.

It is also thrown, in any mode, when:

- The path passed to `asset()` or `preload()` is empty.
- `preload()` gets an empty type. A browser ignores a preload link without an `as` value and says nothing.

## API Reference

```php
<?php

declare(strict_types=1);

namespace Marko\Vite;

class Vite
{
    public function tags(string ...$entries): string;
    public function headTags(?string $entry = null): string;
    public function asset(string $path): string;
    public function preload(string $path, string $as): string;
    public function useDevServer(): bool;
}
```

| Method | Description |
| --- | --- |
| `tags()` | Tags for one or more entries, with nothing repeated. With no arguments, it uses `vite.entry`. |
| `headTags()` | Tags for one entry, or for `vite.entry` when `null`. It calls `tags()`. |
| `asset()` | The dev server URL in development, the hashed URL from the manifest in production. Not escaped. |
| `preload()` | A `<link rel="preload">` tag. It adds `crossorigin` when `$as` is `font`. Attribute values are escaped. |
| `useDevServer()` | Whether `vite.use_dev_server` is on. |

Template functions from `Marko\Vite\View\ViteFunctionProvider`:

| Function | Calls |
| --- | --- |
| `vite(entries...)` | `Vite::tags()`, printed unescaped |
| `vite_asset(path)` | `Vite::asset()`, escaped by the engine |
| `vite_preload(path, as)` | `Vite::preload()`, printed unescaped |

## Related Packages

- [`marko/config`](/docs/packages/config/) — provides the configuration repository
- [`marko/view`](/docs/packages/view/): optional, provides the template function system that `vite()`, `vite_asset()` and `vite_preload()` use. Install it with an engine such as [`marko/view-latte`](/docs/packages/view-latte/) or [`marko/view-twig`](/docs/packages/view-twig/)
- [`marko/env`](/docs/packages/env/) — loads a `.env` file into the environment that `config/vite.php` reads with [`Env`](/docs/packages/config/#environment-variables). Installed by the [skeleton](/docs/packages/skeleton/), not by this package
