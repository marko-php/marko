# Marko Skeleton

Application skeleton for the [Marko Framework](https://marko.build).

## Installation

```bash
composer create-project marko/skeleton my-app
cd my-app
```

## What's Included

- `public/index.php` — Web entry point
- `app/` — Your application modules
- `app/hello/` — Starter module that answers `GET /` with `Hello from Marko!`
- `modules/` — Third-party modules
- `config/` — Root configuration
- `storage/` — Logs, cache, sessions
- `tests/` — Your tests, with `tests/Pest.php` as the Pest bootstrap
- `.env.example` — Environment template

## Getting Started

1. Copy `.env.example` to `.env`
2. Install dev tools: `composer install`
3. Start the dev server: `marko up` (or `vendor/bin/marko up` without the global `marko/cli`)
4. Visit http://localhost:8000 to see `Hello from Marko!`, served by `app/hello/src/Controller/HelloController.php`

The skeleton installs Pest and `marko/testing`, and its `phpunit.xml` covers `app/`, `modules/` and `tests/` and sets `APP_ENV=testing`. The shipped `tests/Pest.php` binds `Marko\Testing\TestCase` as the base test case. `marko/testing` registers the PSR-4 autoloaders for `app/*` and `modules/*` itself, when Pest boots and before each test.

Run tests with:

```bash
composer test
```

## Next Steps

Edit the response in `app/hello/src/Controller/HelloController.php`, or delete `app/hello/` when you no longer want it. To add your own module, create a folder inside `app/` (for example `app/foo/`, with a `composer.json` that maps `App\Foo\` to `src/` and sets `extra.marko.module` to `true`), then add a controller. Routes are declared with attributes. Use a path other than `/`, which the starter owns:

```php
<?php

declare(strict_types=1);

namespace App\Foo\Controller;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

class FooController
{
    #[Get('/foo')]
    public function index(): Response
    {
        return new Response(
            body: 'Hello from Foo!',
        );
    }
}
```

See [Your First Application](https://marko.build/docs/getting-started/first-application/) for the full walkthrough, including the module's `composer.json`.

## Documentation

- [Your First Application](https://marko.build/docs/getting-started/first-application/)
- [Project Structure](https://marko.build/docs/getting-started/project-structure/)
- [Full Documentation](https://marko.build/docs/)
