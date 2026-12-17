---
title: Create a Custom Module
description: Build a reusable Marko module from scratch --- the right way.
---

This tutorial walks you through creating a module that other Marko applications can install via Composer. We'll build a simple analytics module that tracks page views.

## What You'll Build

- A reusable Composer-installable Marko module
- An entity-driven database schema for page views
- An interface/implementation pair for page view analytics
- Middleware that automatically tracks page views
- Unit tests for the analytics logic

## Prerequisites

- PHP 8.6.0+
- Composer 2.x
- A working Marko project (see [Build a Blog](/docs/tutorials/build-a-blog/))

## Step 1: Module Structure

Create the module inside your project's `modules/` directory. Marko discovers modules there without a Composer install, so you can build and test it in a running application before publishing it:

```
modules/acme/analytics/
├── src/
│   ├── AnalyticsInterface.php
│   ├── DatabaseAnalytics.php
│   ├── Entity/
│   │   └── PageView.php
│   └── Middleware/
│       └── TrackPageViewMiddleware.php
├── tests/
│   └── Unit/
│       └── DatabaseAnalyticsTest.php
├── composer.json
└── module.php
```

File names in the steps below are relative to `modules/acme/analytics/`.

## Step 2: Define the Entity

Marko uses entity-driven schemas --- define your database structure with attributes on an Entity class, then `marko db:migrate` auto-generates migrations:

```php title="src/Entity/PageView.php"
<?php

declare(strict_types=1);

namespace Acme\Analytics\Entity;

use DateTimeImmutable;
use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Index;
use Marko\Database\Attributes\Table;
use Marko\Database\Entity\Entity;

#[Table('page_views')]
#[Index(['path'])]
#[Index(['user_id'])]
class PageView extends Entity
{
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    #[Column]
    public string $path;

    #[Column]
    public ?string $userId = null;

    #[Column]
    public DateTimeImmutable $viewedAt;

    public function __construct(
        string $path,
        ?string $userId = null,
        ?DateTimeImmutable $viewedAt = null,
    ) {
        $this->path = $path;
        $this->userId = $userId;
        $this->viewedAt = $viewedAt ?? new DateTimeImmutable();
    }
}
```

Then generate and run the migration:

```bash
marko db:migrate
```

## Step 3: Define the Interface

Always start with the contract:

```php title="src/AnalyticsInterface.php"
<?php

declare(strict_types=1);

namespace Acme\Analytics;

interface AnalyticsInterface
{
    public function trackPageView(
        string $path,
        ?string $userId = null,
    ): void;

    public function getPageViews(string $path): int;
}
```

## Step 4: Implement It

```php title="src/DatabaseAnalytics.php"
<?php

declare(strict_types=1);

namespace Acme\Analytics;

use DateTimeImmutable;
use Marko\Database\Query\QueryBuilderFactoryInterface;

readonly class DatabaseAnalytics implements AnalyticsInterface
{
    public function __construct(
        private QueryBuilderFactoryInterface $queryBuilderFactory,
    ) {}

    public function trackPageView(
        string $path,
        ?string $userId = null,
    ): void {
        $this->queryBuilderFactory->create()->table('page_views')->insert([
            'path' => $path,
            'user_id' => $userId,
            'viewed_at' => new DateTimeImmutable(),
        ]);
    }

    public function getPageViews(string $path): int
    {
        return $this->queryBuilderFactory->create()
            ->table('page_views')
            ->where('path', '=', $path)
            ->count();
    }
}
```

A query builder keeps its conditions between calls, so a service that runs more than one query asks the factory for a fresh builder each time. The builder stores the date in the database timezone.

## Step 5: Wire It Up

```php title="module.php"
<?php

declare(strict_types=1);

use Acme\Analytics\AnalyticsInterface;
use Acme\Analytics\DatabaseAnalytics;
use Acme\Analytics\Middleware\TrackPageViewMiddleware;

return [
    'bindings' => [
        AnalyticsInterface::class => DatabaseAnalytics::class,
    ],
    'singletons' => [
        DatabaseAnalytics::class,
    ],
    'globalMiddleware' => [
        TrackPageViewMiddleware::class,
    ],
];
```

`globalMiddleware` runs the middleware you'll write in Step 7 on every matched route.

This module is meant for other apps to install, so think about who chooses the implementation. Here `DatabaseAnalytics` is the implementation, so it goes under `bindings`, and an app replaces it by binding `AnalyticsInterface` in its own `app/` module. If your package only shipped a backup that a driver package should override, you would declare it under [`fallbacks`](/docs/concepts/dependency-injection/#fallbacks) instead.

## Step 6: Create the `composer.json`

```json title="composer.json"
{
    "name": "acme/analytics",
    "description": "Page view analytics for Marko applications",
    "type": "marko-module",
    "require": {
        "php": "^8.6.0",
        "marko/core": "*",
        "marko/database": "*",
        "marko/routing": "*"
    },
    "autoload": {
        "psr-4": {
            "Acme\\Analytics\\": "src/"
        }
    },
    "extra": {
        "marko": {
            "module": true
        }
    }
}
```

`extra.marko.module` is what makes Marko discover the package. Before you publish, replace `*` with the Marko version you tested against.

## Step 7: Add Middleware

```php title="src/Middleware/TrackPageViewMiddleware.php"
<?php

declare(strict_types=1);

namespace Acme\Analytics\Middleware;

use Acme\Analytics\AnalyticsInterface;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;
use Marko\Routing\Middleware\MiddlewareInterface;

readonly class TrackPageViewMiddleware implements MiddlewareInterface
{
    public function __construct(
        private AnalyticsInterface $analytics,
    ) {}

    public function handle(
        Request $request,
        callable $next,
    ): Response {
        $response = $next($request);

        // Track after the controller has run, so a request that throws is not counted
        $this->analytics->trackPageView(path: $request->path());

        return $response;
    }
}
```

Visit any page of your application and a row appears in `page_views`.

To record the user too, inject `AuthManager` from [`marko/authentication`](/docs/packages/authentication/) and pass its `id()`, cast to a string, as `userId`. Add `marko/authentication` to the module's `require` as well. `id()` asks the application's default guard, so every application that installs the module then needs a user provider (a `UserProviderInterface` binding, or a class named in `authentication.providers`) and whatever its default guard needs. A session guard, the default, needs a session driver; a token guard does not.

## Step 8: Write Tests

```php title="tests/Unit/DatabaseAnalyticsTest.php"
<?php

declare(strict_types=1);

use Acme\Analytics\AnalyticsInterface;
use Marko\Testing\Database\RefreshDatabase;
use Marko\Testing\Database\TestDatabase;

beforeEach(function () {
    // The project root, five levels up from modules/acme/analytics/tests/Unit
    $database = TestDatabase::boot(dirname(__DIR__, 5));

    $this->refresh = new RefreshDatabase($database);
    $this->refresh->begin();
    $this->analytics = $database->application()->container->get(AnalyticsInterface::class);
});

afterEach(function () {
    $this->refresh->rollback();
});

test('tracks a page view', function () {
    $this->analytics->trackPageView('/test/hello-world');

    expect($this->analytics->getPageViews('/test/hello-world'))->toBe(1);
});

test('counts page views for a specific path', function () {
    $this->analytics->trackPageView('/test/hello-world');
    $this->analytics->trackPageView('/test/hello-world');
    $this->analytics->trackPageView('/test/about');

    expect($this->analytics->getPageViews('/test/hello-world'))->toBe(2)
        ->and($this->analytics->getPageViews('/test/about'))->toBe(1);
});
```

`TestDatabase` boots your application and uses its configured database. `RefreshDatabase` runs each test in a transaction and rolls it back, so no test rows are left behind. Run the tests from the project root. Pest needs a `tests/` directory there, even an empty one:

```bash
mkdir -p tests
./vendor/bin/pest modules/acme/analytics/tests
```

## Step 9: Publish It

To share the module, move `modules/acme/analytics` to its own Git repository and submit it to [Packagist](https://packagist.org). Other Marko applications then install it and create its table with:

```bash
composer require acme/analytics
marko db:migrate
```

## What You've Learned

- How to structure a Marko module with proper directory layout
- Defining entity-driven database schemas with `#[Table]`, `#[Column]`, and `#[Index]` attributes
- Separating interface from implementation for extensibility
- Wiring bindings and singletons in `module.php`, and when a package declares `fallbacks` instead
- Creating a `composer.json` with the `marko-module` type
- Building middleware that integrates with the [request lifecycle](/docs/packages/routing/)
- Writing unit tests for module functionality

## Next Steps

- [Modularity](/docs/concepts/modularity/) --- understand the module system in depth
- [Preferences](/docs/concepts/preferences/) --- let users replace your classes
- [Plugins](/docs/concepts/plugins/) --- let users extend your methods
