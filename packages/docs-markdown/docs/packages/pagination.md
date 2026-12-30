---
title: marko/pagination
description: Offset and cursor pagination with API-ready serialization --- paginate any result set without coupling to your data layer.
---

Offset and cursor pagination with API-ready serialization --- paginate any result set without coupling to your data layer. Pagination provides two strategies: offset-based (traditional page numbers) and cursor-based (for large or real-time datasets). Both produce structured arrays ready for JSON API responses. A config helper enforces per-page limits so clients cannot request unbounded result sets.

## Installation

```bash
composer require marko/pagination
```

## Usage

### Offset Pagination

The most common approach --- pass items, total count, per-page, and current page:

```php
use Marko\Pagination\OffsetPaginator;

$paginator = new OffsetPaginator(
    $items,
    150,
    15,
    3,
);

$paginator->items();        // Items for page 3
$paginator->hasMorePages(); // true
$paginator->lastPage();     // 10
$paginator->nextPage();     // 4
$paginator->previousPage(); // 2
```

### Cursor Pagination

For large datasets or infinite scroll, use cursor-based pagination:

```php
use Marko\Pagination\Cursor;
use Marko\Pagination\CursorPaginator;

$cursor = new Cursor(['id' => 42]);

$paginator = new CursorPaginator(
    $items,
    20,
    $cursor,
    new Cursor(['id' => 62]),
);

$paginator->hasMorePages();           // true
$paginator->nextCursor()->encode();   // URL-safe base64 cursor string
```

### Decoding Cursors from Requests

Take the cursor string from the query string with `#[FromQuery]`, and decode it. The first page has no cursor:

```php
use Marko\Pagination\Cursor;
use Marko\Routing\Attributes\FromQuery;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

#[Get('/shows')]
public function index(#[FromQuery] ?string $cursor = null): Response
{
    $lastId = $cursor === null ? null : Cursor::decode($cursor)->parameter('id');

    // ...
}
```

A string that is not a cursor makes `Cursor::decode()` throw `InvalidCursorException`, and the client gets a `400`. You do not need to catch it.

### API Response Serialization

Both paginators serialize to a structured array:

```php
$response = $paginator->toArray();
// ['items' => [...], 'meta' => [...], 'links' => [...]]
```

In JSON, a paginator takes the same form, so it can go into a response as it is. Dates in the items are written as [RFC 3339 strings](/docs/packages/routing/#dates-in-json):

```php
return Response::json($paginator);
return Response::json(['shows' => $paginator, 'genres' => $genres]);
```

An action that returns the paginator itself, without `Response::json()`, must return `$paginator->toArray()`.

Offset paginators include `total`, `per_page`, `current_page`, and `last_page` in `meta`, with `previous` and `next` page numbers in `links`. Cursor paginators include `per_page` and `has_more` in `meta`, with URL-safe base64 `previous` and `next` cursor strings in `links`. A `Cursor` on its own becomes the same cursor string.

`OffsetPaginator`, `CursorPaginator` and `Cursor` do this by implementing `JsonSerializable`. The interfaces do not require it: if you write your own paginator, implement `JsonSerializable` too, or its JSON is `{}` when its properties are private.

### Clamping Per-Page Values

Use `PaginationConfig` to enforce server-side limits on client-requested page sizes:

```php
use Marko\Pagination\Config\PaginationConfig;

public function __construct(
    private PaginationConfig $paginationConfig,
) {}

public function list(
    int $requestedPerPage,
): array {
    $perPage = $this->paginationConfig->clampPerPage($requestedPerPage);
    // $perPage is between 1 and max_per_page
}
```

`PaginationConfig` reads from the [config](/docs/packages/config/) repository using `pagination.per_page` and `pagination.max_per_page` keys. `pagination.max_per_page` must be 1 or more. If it is lower, the application throws `PaginationException` at boot.

## Customization

Extend `OffsetPaginator` or `CursorPaginator` to add custom serialization or metadata, and create your class where you would have created the original. Paginators are built with `new`, not by the container, so a [Preference](/docs/packages/core/) does not replace them.

```php title="app/web/src/Pagination/MyPaginator.php"
<?php

declare(strict_types=1);

namespace App\Web\Pagination;

use Marko\Pagination\OffsetPaginator;

class MyPaginator extends OffsetPaginator
{
    public function toArray(): array
    {
        $data = parent::toArray();
        $data['meta']['has_previous'] = $this->previousPage() !== null;

        return $data;
    }
}
```

The JSON form follows `toArray()`, so it has the extra key too.

## API Reference

### PaginatorInterface (Offset)

```php
public function items(): array;
public function total(): int;
public function perPage(): int;
public function currentPage(): int;
public function lastPage(): int;
public function hasMorePages(): bool;
public function previousPage(): ?int;
public function nextPage(): ?int;
public function toArray(): array;
```

### CursorPaginatorInterface

```php
public function items(): array;
public function perPage(): int;
public function hasMorePages(): bool;
public function cursor(): ?CursorInterface;
public function nextCursor(): ?CursorInterface;
public function previousCursor(): ?CursorInterface;
public function toArray(): array;
```

### CursorInterface

```php
public function parameters(): array;
public function parameter(string $name): mixed;
public function encode(): string;
public static function decode(string $encoded): static;
```

### PaginationConfig

A [typed config object](/docs/packages/config/#typed-config-objects) for the `pagination.*` keys, marked `#[ConfigSection('pagination')]`. It is a `readonly` class with public properties and one method:

```php
public int $perPage;    // from pagination.per_page
public int $maxPerPage; // from pagination.max_per_page
public function clampPerPage(int $requested): int; // between 1 and $maxPerPage
```

A missing key, a value of the wrong type, and a `max_per_page` below 1 (`PaginationException`) stop the boot.

### PaginationException

Thrown when invalid values are provided. Extends [`MarkoException`](/docs/packages/core/) with context and suggestions.

| Factory Method | Trigger |
|---|---|
| `invalidPage(int $page)` | Page number less than 1 |
| `invalidPerPage(int $perPage)` | Per-page value less than 1 |
| `invalidMaxPerPage(int $value)` | `pagination.max_per_page` less than 1 |
| `invalidCursor(string $encoded)` | Cursor string that cannot be base64/JSON decoded |

`invalidCursor()` returns `InvalidCursorException`, a subclass that is a `400` HTTP exception, so catching `PaginationException` still catches it. The other factories return plain `PaginationException` instances, which are not HTTP exceptions.
