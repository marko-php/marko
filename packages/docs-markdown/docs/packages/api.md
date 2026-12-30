---
title: marko/api
description: Transform entities into consistent JSON API responses --- define resource classes once and use them everywhere in your API controllers.
---

Transform entities into consistent JSON API responses --- define resource classes once and use them everywhere in your API controllers. Resource classes map your domain entities to JSON output, keeping serialization logic out of controllers and models. Every response wraps its payload in a `data` key for consistency. Collections add a `meta` key automatically when pagination is attached. Conditional fields let you include or omit data based on runtime context without cluttering your `toArray()` logic.

## Installation

```bash
composer require marko/api
```

## Usage

### Defining a Resource

Extend `JsonResource` and implement `toArray()` to define the field mapping:

```php title="app/blog/src/Resource/PostResource.php"
<?php

declare(strict_types=1);

namespace App\Blog\Resource;

use Marko\Api\Resource\JsonResource;

class PostResource extends JsonResource
{
    public function toArray(): array
    {
        return [
            'title'  => $this->resource->title,
            'slug'   => $this->resource->slug,
            'body'   => $this->resource->body,
            'author' => $this->resource->author,
        ];
    }
}
```

A date can go into the array as it is. `'published_at' => $this->resource->publishedAt` becomes `"2026-12-18T09:30:00-05:00"` in the response. For another format, call `format()` in `toArray()`. See [Dates in JSON](/docs/packages/routing/#dates-in-json). A value that cannot be written as JSON, such as a closure, throws; see [Values That Cannot Be Written as JSON](/docs/packages/routing/#values-that-cannot-be-written-as-json).

A resource reads the properties itself, so it can include a property marked [`#[Hidden]`](/docs/packages/database/#hidden-properties) on purpose: `'email' => $this->resource->email`. An entity that you put into a resource as it is, such as `author` above, is written without its hidden properties.

### Using a Resource in a Controller

Call `toResponse()` to get a `Response` with the data wrapped in `{"data": {...}}`:

```php title="app/blog/src/Controller/PostController.php"
<?php

declare(strict_types=1);

namespace App\Blog\Controller;

use App\Blog\Repository\PostRepository;
use App\Blog\Resource\PostResource;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

class PostController
{
    public function __construct(
        private PostRepository $postRepository,
    ) {}

    #[Get('/posts/{slug}')]
    public function show(
        string $slug,
    ): Response {
        $post = $this->postRepository->findOneByOrFail(['slug' => $slug]);

        return new PostResource($post)->toResponse();
    }
}
```

`findOneByOrFail()` answers `404` when no post has the slug.

The response body:

```json
{
    "data": {
        "title": "Hello World",
        "slug": "hello-world",
        "body": "...",
        "author": "Jane"
    }
}
```

### Resource Collections with Pagination

Pass an array of items and the resource class to `ResourceCollection`. Chain `withPagination()` to append pagination meta automatically:

```php title="app/blog/src/Controller/PostController.php"
<?php

declare(strict_types=1);

namespace App\Blog\Controller;

use App\Blog\Repository\PostRepository;
use App\Blog\Resource\PostResource;
use Marko\Api\Resource\ResourceCollection;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

class PostController
{
    public function __construct(
        private PostRepository $postRepository,
    ) {}

    #[Get('/posts')]
    public function index(): Response
    {
        // Your own repository method, returning a PaginatorInterface (see marko/pagination)
        $paginator = $this->postRepository->paginate(perPage: 15);

        return new ResourceCollection(
            $paginator->items(),
            PostResource::class,
        )
            ->withPagination($paginator)
            ->toResponse();
    }
}
```

The response body:

```json
{
    "data": [
        { "title": "Hello World", "slug": "hello-world", "body": "...", "author": "Jane" }
    ],
    "meta": {
        "page": 1,
        "per_page": 15,
        "total": 42,
        "total_pages": 3
    }
}
```

Use `additional()` to merge extra keys into `meta`:

```php
use Marko\Api\Resource\ResourceCollection;

return new ResourceCollection($items, PostResource::class)
    ->withPagination($paginator)
    ->additional(['category' => 'news'])
    ->toResponse();
```

### Resources in Other Response Data

A resource or a collection can go into `Response::json()` next to other data:

```php
use Marko\Api\Resource\ResourceCollection;
use Marko\Routing\Http\Response;

return Response::json([
    'post' => new PostResource($post),
    'related' => new ResourceCollection($related, RelatedPostResource::class),
]);
```

```json
{
    "post": { "title": "Hello World", "slug": "hello-world", "body": "...", "author": "Jane" },
    "related": [{ "title": "Second Post", "slug": "second-post" }]
}
```

### Conditional Fields

Use `when()` to include a field only when a condition is true. When false, the field is omitted entirely from the response:

```php title="app/blog/src/Resource/PostResource.php"
<?php

declare(strict_types=1);

namespace App\Blog\Resource;

use Marko\Api\Resource\JsonResource;

class PostResource extends JsonResource
{
    public function toArray(): array
    {
        return [
            'title'     => $this->resource->title,
            'slug'      => $this->resource->slug,
            'body'      => $this->resource->body,
            'author'    => $this->resource->author,
            'edit_url'  => $this->when(
                $this->resource->isEditable,
                '/posts/' . $this->resource->slug . '/edit',
            ),
        ];
    }
}
```

When `isEditable` is `false`, `edit_url` does not appear in the output at all.

### Omitting Fields with MissingValue

Use `missing()` as a sentinel to unconditionally exclude a field. This is useful when building resources dynamically:

```php title="app/blog/src/Resource/PostResource.php"
<?php

declare(strict_types=1);

namespace App\Blog\Resource;

use Marko\Api\Resource\JsonResource;

class PostResource extends JsonResource
{
    public function toArray(): array
    {
        return [
            'title'    => $this->resource->title,
            'slug'     => $this->resource->slug,
            'internal' => $this->missing(),
        ];
    }
}
```

`internal` is always omitted from the JSON output.

### Collections and Nested Resources

`when()` and `missing()` are honoured everywhere a resource is serialized, not only for a single top-level resource:

- Every item in a `ResourceCollection` is resolved through its resource's filtered output, so `ResourceCollection::toArray()` and `toResponse()` hide the same fields as `JsonResource::toResponse()`.
- A resource or resource collection returned as a field value inside `toArray()` is filtered the same way.
- A resource or a `ResourceCollection` nested in other response data, a list or a [paginator](/docs/packages/pagination/) is written in its own form, the same as `toResponse()` gives. The `data` key, and the `meta` from `withPagination()` and `additional()`, are only added by `toResponse()`. This also applies to Inertia props, broadcasts, webhooks and plain `json_encode()`.
- Filtering recurses into nested plain arrays. Hidden entries removed from a list are re-indexed, so the list still encodes as a JSON array.

```php title="app/blog/src/Resource/UserResource.php"
<?php

declare(strict_types=1);

namespace App\Blog\Resource;

use Marko\Api\Resource\JsonResource;
use Marko\Api\Resource\ResourceCollection;

class UserResource extends JsonResource
{
    public function toArray(): array
    {
        return [
            'id'        => $this->resource->id,
            'api_token' => $this->when($this->resource->isOwner, $this->resource->apiToken),
            'profile'   => [
                'name'  => $this->resource->name,
                'email' => $this->when($this->resource->isOwner, $this->resource->email),
            ],
        ];
    }
}

// Both omit api_token and profile.email for non-owners:
new UserResource($user)->toResponse();
new ResourceCollection($users, UserResource::class)->toResponse();
```

`toArray()` returns the raw mapping with the `ConditionalValue` and `MissingValue` wrappers still in it. Call `resolve()` when you need the filtered array yourself. `ConditionalValue` and `MissingValue` implement `JsonSerializable` and throw an `ApiResourceException` if they reach JSON encoding unresolved, so a hidden field fails loudly instead of leaking.

To change the form of a resource everywhere, override `resolve()`. A `jsonSerialize()` of your own is used where the resource itself is encoded, but not inside another resource, in a `ResourceCollection` or in `toResponse()`.

Resources whose `toArray()` contain each other without end never finish. Leave one direction out.

## Customization

To change the resource response format application-wide, put it in an abstract base class and extend that from your resources instead of `JsonResource`. A [Preference](/docs/packages/core/) has no effect on `JsonResource` or `ResourceCollection`: your code creates them with `new`, not through the container.

```php title="app/api/src/Resource/WrappedJsonResource.php"
<?php

declare(strict_types=1);

namespace App\Api\Resource;

use Marko\Api\Resource\JsonResource;
use Marko\Routing\Http\Response;

abstract class WrappedJsonResource extends JsonResource
{
    public function toResponse(): Response
    {
        return Response::json([
            'data'    => $this->resolve(),
            'version' => '1.0',
        ]);
    }
}
```

## API Reference

### JsonResource (abstract)

```php
<?php

declare(strict_types=1);

namespace Marko\Api\Resource;

use JsonSerializable;
use Marko\Api\Contracts\ResourceInterface;
use Marko\Api\Value\ConditionalValue;
use Marko\Api\Value\MissingValue;
use Marko\Routing\Http\Response;

abstract class JsonResource implements ResourceInterface, JsonSerializable
{
    public function __construct(public readonly mixed $resource);
    abstract public function toArray(): array;
    public function resolve(): array;
    public function jsonSerialize(): mixed; // the result of resolve()
    public function toResponse(): Response;
    protected function when(
        bool $condition,
        mixed $value,
    ): ConditionalValue;
    protected function missing(): MissingValue;
    protected function filterArray(array $array): array;
}
```

### ResourceCollection

```php
<?php

declare(strict_types=1);

namespace Marko\Api\Resource;

use JsonSerializable;
use Marko\Api\Contracts\ResourceCollectionInterface;
use Marko\Pagination\Contracts\PaginatorInterface;
use Marko\Routing\Http\Response;

class ResourceCollection implements ResourceCollectionInterface, JsonSerializable
{
    public function __construct(
        array $items,
        string $resourceClass,
    );
    public function toArray(): array;
    public function jsonSerialize(): mixed;
    public function toResponse(): Response;
    public function withPagination(PaginatorInterface $paginator): static;
    public function additional(array $meta): static;
}
```

### ResourceInterface

```php
<?php

declare(strict_types=1);

namespace Marko\Api\Contracts;

use Marko\Routing\Http\Response;

interface ResourceInterface
{
    public function toArray(): array;
    public function toResponse(): Response;
}
```

### ResourceCollectionInterface

```php
<?php

declare(strict_types=1);

namespace Marko\Api\Contracts;

use Marko\Pagination\Contracts\PaginatorInterface;
use Marko\Routing\Http\Response;

interface ResourceCollectionInterface
{
    public function toArray(): array;
    public function toResponse(): Response;
    public function withPagination(PaginatorInterface $paginator): static;
}
```

A class of your own that implements `ResourceInterface` or `ResourceCollectionInterface` without extending Marko's classes should implement `JsonSerializable` too, so that it has its own form in other response data:

```php
public function jsonSerialize(): mixed
{
    return $this->toArray();
}
```

### ConditionalValue

```php
<?php

declare(strict_types=1);

namespace Marko\Api\Value;

use JsonSerializable;

readonly class ConditionalValue implements JsonSerializable
{
    public function __construct(
        public bool $condition,
        public mixed $value,
    );
    public function resolve(): mixed;
    public function jsonSerialize(): never; // throws ApiResourceException
}
```

### MissingValue

```php
<?php

declare(strict_types=1);

namespace Marko\Api\Value;

use JsonSerializable;

class MissingValue implements JsonSerializable
{
    public function jsonSerialize(): never; // throws ApiResourceException
}
```

### ApiResourceException

```php
<?php

declare(strict_types=1);

namespace Marko\Api\Exceptions;

use Marko\Core\Exceptions\MarkoException;

class ApiResourceException extends MarkoException
{
    public static function unresolvedValue(string $valueClass): self;
}
```

Inherits `getContext()` and `getSuggestion()` from `MarkoException`.
