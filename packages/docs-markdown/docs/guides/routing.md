---
title: Routing
description: Define routes with PHP attributes, bind request input, name routes, and protect them with middleware.
---

Marko uses PHP attributes to define routes directly on controller methods. No separate route files, no registration boilerplate.

In development (`APP_ENV=local`) routes are discovered live at boot, so adding or changing a route takes effect on the next request. In production the [discovery cache](/docs/packages/core/#discovery-cache) stores them with the rest of discovery, so run `marko discovery:cache` on every deploy --- see [Route Cache](/docs/packages/routing/#route-cache).

## Defining Routes

```php title="app/blog/src/Controller/PostController.php"
<?php

declare(strict_types=1);

namespace App\Blog\Controller;

use Marko\Routing\Attributes\Delete;
use Marko\Routing\Attributes\FromBody;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Post;
use Marko\Routing\Http\Response;

class PostController
{
    #[Get('/posts')]
    public function index(): Response
    {
        return Response::json(['posts' => []]);
    }

    #[Get('/posts/{id}')]
    public function show(int $id): Response
    {
        return Response::json(['id' => $id]);
    }

    #[Post('/posts')]
    public function store(#[FromBody] string $title): Response
    {
        return Response::json(['title' => $title], 201);
    }

    #[Delete('/posts/{id}')]
    public function destroy(int $id): Response
    {
        return new Response(statusCode: 204);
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

### Entities

To get an entity instead of its id, put `#[BindEntity]` from [`marko/database`](/docs/packages/database/) on the parameter and name the repository that loads it:

```php
use App\Blog\Entity\Post;
use App\Blog\Repository\PostRepository;
use Marko\Database\Attributes\BindEntity;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

#[Get('/posts/{post}')]
public function show(
    #[BindEntity(PostRepository::class)] Post $post,
): Response {
    return Response::json(data: ['title' => $post->title]);
}
```

The action runs only when the post exists. Otherwise the response is a `404`. You can also look an entity up by another property, such as a slug, or limit it to its owner. See [Entities from Route Parameters](/docs/packages/database/#entities-from-route-parameters).

## Request Input

An action gets the query string and the body through attributes on its parameters:

| Attribute | Reads from |
|---|---|
| `#[FromQuery]` | The query string |
| `#[FromBody]` | Form fields, or the JSON body of a JSON request |
| `#[FromInput]` | The body first, then the query string |

```php
use App\Blog\Entity\PostStatus;
use Marko\Routing\Attributes\FromBody;
use Marko\Routing\Attributes\FromQuery;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Post;
use Marko\Routing\Http\Response;

#[Get('/posts')]
public function index(
    #[FromQuery] int $page = 1,
    #[FromQuery] PostStatus $status = PostStatus::Published, // a string-backed enum
): Response { /* ... */ }

#[Post('/posts')]
public function store(
    #[FromBody] string $title,
    #[FromBody] bool $published = false,
): Response { /* ... */ }
```

The router converts each value to the type you declare, so you need no casts. A missing required value, or one that does not fit the type, is answered with a `400`. A parameter without an attribute never reads the request: `?published=1` cannot set a value you did not expose.

The attributes check types, not your own rules, such as a minimum length. For those, see [Validation](/docs/guides/validation/). For the conversion rules, see [Binding Request Input](/docs/packages/routing/#binding-request-input).

### The Current User

`#[CurrentUser]` from [`marko/authentication`](/docs/packages/authentication/) passes the logged-in user with your own type:

```php
use App\Blog\Entity\User;
use Marko\Authentication\Attributes\CurrentUser;
use Marko\Authentication\Middleware\AuthMiddleware;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Middleware;
use Marko\Routing\Http\Response;

#[Get('/account')]
#[Middleware(AuthMiddleware::class)]
public function show(#[CurrentUser] User $user): Response
{
    return Response::json(data: ['name' => $user->name]);
}
```

See [The Current User in Controllers](/docs/packages/authentication/#the-current-user-in-controllers).

## Named Routes

Give a route a `name`, and build its URL from the name. When the path changes, every link and redirect follows:

```php
#[Get('/posts/{post}', name: 'posts.show')]
public function show(
    #[BindEntity(PostRepository::class)] Post $post,
): Response { /* ... */ }
```

In a template, use `route()`:

```latte
<a href={route('posts.show', [post: $post->id])}>{$post->title}</a>
```

```twig
<a href="{{ route('posts.show', {post: post.id}) }}">{{ post.title }}</a>
```

In PHP, inject `UrlGeneratorInterface` and call `route('posts.show', ['post' => $post->id])`. An unknown name or a missing parameter throws an exception, so a broken link does not stay hidden. To put one prefix before all paths and names of a controller, use [`#[RoutePrefix]`](/docs/packages/routing/#route-prefixes).

### Redirects

Inject `RedirectorInterface` to redirect to a named route:

```php title="app/blog/src/Controller/PostController.php"
<?php

declare(strict_types=1);

namespace App\Blog\Controller;

use App\Blog\Service\PostService;
use Marko\Routing\Attributes\FromBody;
use Marko\Routing\Attributes\Post;
use Marko\Routing\Http\Response;
use Marko\Routing\RedirectorInterface;

class PostController
{
    public function __construct(
        private PostService $postService,
        private RedirectorInterface $redirector,
    ) {}

    #[Post('/posts', name: 'posts.store')]
    public function store(#[FromBody] string $title): Response
    {
        $post = $this->postService->create($title);

        return $this->redirector->toRoute('posts.show', ['post' => $post->id]);
    }
}
```

To tell the user what happened, use `MessageResponderInterface` from [`marko/session`](/docs/packages/session/#answering-with-a-message). A browser gets a flash message and the redirect. A client that asks for JSON gets the message as JSON. Inject it like the redirector, as `private MessageResponderInterface $messageResponder`:

```php
return $this->messageResponder->success('Post saved.', redirectTo: 'posts.index');
```

## Middleware

Apply middleware to a route with the `#[Middleware]` attribute:

```php title="app/admin/src/Controller/AdminController.php"
<?php

declare(strict_types=1);

namespace App\Admin\Controller;

use Marko\Authentication\Middleware\AuthMiddleware;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Middleware;
use Marko\Routing\Http\Response;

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

### Whole Controllers

Put `#[Middleware]` on the class to apply it to every route of the controller. Classes that extend it inherit the middleware, so a base controller can protect a whole area:

```php title="app/account/src/Controller/AccountController.php"
<?php

declare(strict_types=1);

namespace App\Account\Controller;

use Marko\Authentication\Middleware\AuthMiddleware;
use Marko\Routing\Attributes\Middleware;

#[Middleware(AuthMiddleware::class)]
abstract class AccountController {}
```

```php title="app/account/src/Controller/OrderController.php"
<?php

declare(strict_types=1);

namespace App\Account\Controller;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

class OrderController extends AccountController
{
    #[Get('/account/orders', name: 'account.orders')]
    public function index(): Response
    {
        // Only logged-in users reach this
    }
}
```

`#[Middleware]` on a method adds to the middleware of the class. To leave one out on a single route, use [`#[WithoutMiddleware]`](/docs/packages/routing/#skipping-middleware).

### Rate Limits

[`marko/ratelimiter`](/docs/packages/ratelimiter/) limits how often a client may call a route. Add its middleware, and set the limit with `#[RateLimit]`:

```php
use Marko\RateLimiter\Attributes\RateLimit;
use Marko\RateLimiter\Middleware\RateLimitMiddleware;
use Marko\Routing\Attributes\FromBody;
use Marko\Routing\Attributes\Middleware;
use Marko\Routing\Attributes\Post;
use Marko\Routing\Http\Response;

#[Post('/newsletter')]
#[Middleware(RateLimitMiddleware::class)]
#[RateLimit(maxAttempts: 5, decaySeconds: 60)]
public function subscribe(#[FromBody] string $email): Response { /* ... */ }
```

A client that goes over the limit gets a `429`. The package needs a cache driver to count. See [Per-Route Limits](/docs/packages/ratelimiter/#per-route-limits).

## Route Conflict Detection

Marko detects route conflicts at boot time, not at request time. If two controllers register the same path and method, you get a loud error immediately — not a mysterious 404 in production.

## Route Overrides

To override a vendor package's route, replace its controller with a [Preference](/docs/concepts/preferences/) and redeclare the route on your method. Defining the same route in an unrelated controller is a conflict, whatever the module priority:

```php title="app/web/src/Controller/CustomPostController.php"
<?php

declare(strict_types=1);

namespace App\Web\Controller;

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

```php title="app/web/src/Controller/CustomFeedController.php"
<?php

declare(strict_types=1);

namespace App\Web\Controller;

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

```php title="app/myapp/src/Middleware/SecurityHeadersMiddleware.php"
<?php

declare(strict_types=1);

namespace App\MyApp\Middleware;

use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;
use Marko\Routing\Middleware\MiddlewareInterface;

class SecurityHeadersMiddleware implements MiddlewareInterface
{
    public function handle(
        Request $request,
        callable $next,
    ): Response {
        // Code here runs before the controller

        $response = $next($request); // the next middleware or the controller

        return $response->withHeader('X-Frame-Options', 'DENY');
    }
}
```

Change the response with `withHeader()`, `withStatus()` or `withCookie()`. Do not build a new one: that would turn a streamed response into a plain one. See [Decorating Responses](/docs/packages/routing/#decorating-responses).

## Next Steps

- [Validation](/docs/guides/validation/) — check request input
- [Database](/docs/guides/database/) — persist and query data
- [Authentication](/docs/guides/authentication/) — protect routes
- [Middleware deep dive](/docs/concepts/plugins/) — how plugins compare to middleware
- [Routing package reference](/docs/packages/routing/) — full API details
