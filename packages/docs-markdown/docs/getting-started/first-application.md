---
title: Your First Application
description: Build a simple web application with Marko from scratch.
---

This guide walks you through building a simple "Hello World" web application with Marko, introducing key concepts along the way.

## 1. Create the Project

```bash
composer create-project marko/skeleton hello-marko
cd hello-marko
cp .env.example .env
```

## 2. Register Your Module

The project already ships a starter module, `app/hello`, which answers `/`. Your module uses a different path. Create an `app/foo` directory for your local module. It needs a `composer.json` to be recognized as a module:

```json title="app/foo/composer.json"
{
    "name": "app/foo",
    "type": "marko-module",
    "autoload": {
        "psr-4": {
            "App\\Foo\\": "src/"
        }
    },
    "extra": {
        "marko": {
            "module": true
        }
    }
}
```

## 3. Create a Controller

Controllers handle HTTP requests. Create one using PHP attributes to define routes:

```php title="app/foo/src/Controller/HelloController.php"
<?php

declare(strict_types=1);

namespace App\Foo\Controller;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

class HelloController
{
    #[Get('/foo')]
    public function index(): Response
    {
        return new Response('Hello from Foo!');
    }
}
```

## 4. Start and Test

```bash
marko up
```

> If `marko` isn't installed yet, run `composer global require marko/cli` first. See [Installation](/docs/getting-started/installation/#install-the-cli) for details.

Open `http://localhost:8000/foo` in your browser and you'll see:

```
Hello from Foo!
```

## 5. Add a JSON Endpoint

Marko makes JSON responses simple. This route also takes a parameter: the `{name}` in the path is passed to the method as `$name`.

```php title="app/foo/src/Controller/ApiController.php"
<?php

declare(strict_types=1);

namespace App\Foo\Controller;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

class ApiController
{
    #[Get('/api/hello/{name}')]
    public function greet(string $name): Response
    {
        return Response::json([
            'message' => "Hello, {$name}!",
            'framework' => 'Marko',
        ]);
    }
}
```

Open `http://localhost:8000/api/hello/world` and you'll see:

```json
{"message":"Hello, world!","framework":"Marko"}
```

## What You've Learned

- **Modules** are Composer packages with `marko.module: true`
- **Routes** are defined with PHP attributes (`#[Get]`, `#[Post]`, etc.)
- **Controllers** are plain classes — no base class inheritance required
- Marko auto-discovers modules in `app/`, `modules/`, and `vendor/`

## Next Steps

- [Learn about project structure](/docs/getting-started/project-structure/) in detail
- [Understand dependency injection](/docs/concepts/dependency-injection/) to wire services together
- [Add a database](/docs/guides/database/) to persist data
