---
title: Routing
description: Define routes with PHP attributes, middleware, and route groups.
---

Marko uses PHP attributes to define routes directly on controller methods. No separate route files, no registration boilerplate.

In development (`APP_ENV=local`) routes are discovered live at boot, so adding or changing a route takes effect on the next request. In production the [discovery cache](/docs/packages/core/#discovery-cache) stores them with the rest of discovery, so run `marko discovery:cache` on every deploy --- see [Route Cache](/docs/packages/routing/#route-cache).

## Defining Routes

```php title="app/blog/src/Controller/PostController.php"
<?php

declare(strict_types=1);

namespace App\Blog\Controller;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Post;
use Marko\Routing\Attributes\Delete;
use Marko\Routing\Http\Response;

class PostController
{
    #[Get('/posts')]
    public function index(): Response
    {
        return Response::json(data: ['posts' => []]);
    }

    #[Get('/posts/{id}')]
    public function show(int $id): Response
    {
        return Response::json(data: ['id' => $id]);
    }

    #[Post('/posts')]
    public function store(): Response
    {
        return Response::json(data: ['created' => true], statusCode: 201);
    }

    #[Delete('/posts/{id}')]
    public function destroy(int $id): Response
    {
        return Response::json(data: [], statusCode: 204);
    }
}
```

## Available HTTP Method Attributes

| Attribute | HTTP Method |
|---|---|
| `#[Get]` | GET |
| `#[Post]` | POST |
| `#[Put]` | PUT |
| `#[Patch]` | PATCH |
| `#[Delete]` | DELETE |

## Route Parameters

Parameters in `{braces}` are automatically injected into the method by name:

```php
#[Get('/users/{userId}/posts/{postId}')]
public function show(
    int $userId,
    int $postId,
): Response
{
    // $userId and $postId are extracted from the URL
}
```

The value is converted to the declared type. A backed enum works too: the value is matched against its cases, so `/orders/{status}` with `OrderStatus $status` gives `OrderStatus::Published` for `/orders/published`. A value that does not fit the type is answered with a `400`. For an enum, the response lists the allowed values. See [Routing](/docs/packages/routing/) for the conversion rules.

To get an entity instead of its id, put `#[BindEntity]` on the parameter. See [Entities from Route Parameters](/docs/packages/database/#entities-from-route-parameters).

## Middleware

Apply middleware to routes using the `#[Middleware]` attribute:

```php
use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Middleware;
use Marko\Authentication\Middleware\AuthMiddleware;

class AdminController
{
    #[Get('/admin/dashboard')]
    #[Middleware(AuthMiddleware::class)]
    public function dashboard(): Response
    {
        // Only authenticated users reach this
    }
}
```

### Multiple Middleware

Pass an array. The `#[Middleware]` attribute can't be repeated on the same method:

```php
#[Get('/admin/settings')]
#[Middleware([AuthMiddleware::class, AdminRoleMiddleware::class])]
public function settings(): Response
{
    // Must be authenticated AND have admin role
}
```

## Route Conflict Detection

Marko detects route conflicts at boot time, not at request time. If two controllers register the same path and method, you get a loud error immediately — not a mysterious 404 in production.

## Route Overrides

To override a vendor package's route, replace its controller with a [Preference](/docs/concepts/preferences/) and redeclare the route on your method. Defining the same route in an unrelated controller is a conflict, whatever the module priority:

```php
use Acme\Blog\Controller\PostController;
use Marko\Core\Attributes\Preference;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

#[Preference(replaces: PostController::class)]
class CustomPostController extends PostController
{
    #[Get('/posts')]
    public function index(): Response
    {
        return new Response('My posts');
    }
}
```

Routes you don't override are inherited from the vendor controller.

## Disabling Routes

To remove a vendor route, replace the controller with a Preference and put `#[DisableRoute]` on an override of the method whose route you want to drop. The attribute takes no parameters, and the override needs no route attribute:

```php
use Acme\Blog\Controller\FeedController;
use Marko\Core\Attributes\Preference;
use Marko\Routing\Attributes\DisableRoute;
use Marko\Routing\Http\Response;

#[Preference(replaces: FeedController::class)]
class CustomFeedController extends FeedController
{
    #[DisableRoute]
    public function rss(): Response
    {
        return parent::rss();
    }
}
```

## Creating Middleware

Middleware implements `MiddlewareInterface`:

```php title="app/myapp/src/Middleware/RateLimitMiddleware.php"
<?php

declare(strict_types=1);

namespace App\MyApp\Middleware;

use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;
use Marko\Routing\Middleware\MiddlewareInterface;

class RateLimitMiddleware implements MiddlewareInterface
{
    public function handle(
        Request $request,
        callable $next,
    ): Response {
        // Before the controller
        $this->checkRateLimit($request);

        // Call the next middleware or controller
        return $next($request);
    }
}
```

## Next Steps

- [Database](/docs/guides/database/) — persist and query data
- [Authentication](/docs/guides/authentication/) — protect routes
- [Middleware deep dive](/docs/concepts/plugins/) — how plugins compare to middleware
- [Routing package reference](/docs/packages/routing/) — full API details
