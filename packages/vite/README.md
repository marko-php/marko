# marko/vite

Vite integration for the Marko Framework — asset manifest resolution and dev-server detection for production builds and HMR.

## Installation

```bash
composer require marko/vite
```

## Quick Example

With `marko/view` and an engine installed, `vite()`, `vite_asset()` and `vite_preload()` work in every template:

```latte
{vite('resources/js/app.js')}
<img src={vite_asset('resources/images/logo.svg')} alt="Company logo">
```

In dev (`vite.use_dev_server = true`), this points at the Vite dev server. In production, it reads `public/build/.vite/manifest.json` and emits hashed tags and URLs. `marko/view` is optional; in PHP, inject `Marko\Vite\Vite` and call `tags()`, `asset()` or `preload()`.

## Documentation

Full usage, API reference, and examples: [marko/vite](https://marko.build/docs/packages/vite/)
