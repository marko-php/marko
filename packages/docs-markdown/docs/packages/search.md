---
title: marko/search
description: Generic search abstraction — add text search to any entity with a database driver included, and write your own driver for an engine such as Elasticsearch, Meilisearch, or Typesense.
---

Generic search abstraction --- add text search to any entity with a database driver included, and write your own driver for an engine such as Elasticsearch, Meilisearch, or Typesense. Search provides a driver-based architecture for querying any entity with filtering, sorting, and pagination. Entities declare their searchable fields and weights by implementing `SearchableInterface`. The `DatabaseSearchDriver` executes SQL LIKE queries across those fields. It is the only driver Marko ships; a driver for another engine implements `SearchInterface` and comes with a `SearchDriverFactoryInterface` that creates it (see [Customization](#customization)).

## Installation

```bash
composer require marko/search
```

This installs `marko/database`, but not a database driver. `DatabaseSearchDriver` needs one: [`marko/database-pgsql`](/docs/packages/database-pgsql/), [`marko/database-mysql`](/docs/packages/database-mysql/) or [`marko/database-sqlite`](/docs/packages/database-sqlite/).

## Usage

### Implementing SearchableInterface

Make any entity searchable by implementing `getSearchableFields()`. Return a map of field names to boost weights. The weights are there for drivers that rank by relevance: `DatabaseSearchDriver` ignores them and returns rows in the order `withSort()` asks for.

```php title="app/blog/src/Entity/Post.php"
<?php

declare(strict_types=1);

namespace App\Blog\Entity;

use Marko\Search\Contracts\SearchableInterface;

class Post implements SearchableInterface
{
    public function getSearchableFields(): array
    {
        return [
            'title' => 2.0,
            'body' => 1.0,
            'tags' => 1.5,
        ];
    }
}
```

### Declaring Filterable, Sortable and Selectable Columns

`DatabaseSearchDriver` only touches columns the entity declares. By default the searchable fields are the only columns a search can filter on, sort by, or return. Implement any of three optional interfaces to widen a list --- each one replaces the default for that list, so name every column it should allow:

```php title="app/blog/src/Entity/Post.php"
<?php

declare(strict_types=1);

namespace App\Blog\Entity;

use Marko\Search\Contracts\FilterableInterface;
use Marko\Search\Contracts\SearchableInterface;
use Marko\Search\Contracts\SelectableInterface;
use Marko\Search\Contracts\SortableInterface;

class Post implements SearchableInterface, FilterableInterface, SortableInterface, SelectableInterface
{
    public function getSearchableFields(): array
    {
        return ['title' => 2.0, 'body' => 1.0];
    }

    // Columns a SearchFilter may target
    public function getFilterableFields(): array
    {
        return ['status', 'category', 'author_id'];
    }

    // Columns SearchCriteria::withSort() may name
    public function getSortableFields(): array
    {
        return ['title', 'created_at'];
    }

    // Columns returned in each result row (the driver never runs SELECT *)
    public function getSelectableFields(): array
    {
        return ['id', 'title', 'slug', 'created_at'];
    }
}
```

| Interface | Method | Default when not implemented |
|---|---|---|
| `FilterableInterface` | `getFilterableFields()` | The searchable fields |
| `SortableInterface` | `getSortableFields()` | The searchable fields |
| `SelectableInterface` | `getSelectableFields()` | The searchable fields |

A filter or sort on any other column throws `SearchException` before any SQL runs, so mapping request parameters straight into `SearchCriteria` cannot filter on, sort by, or read back a column such as `password_hash` or `reset_token`. Without `SelectableInterface` the rows do not include the primary key, so declare `id` there when a listing links to each row.

### Building Search Criteria

`SearchCriteria` is an immutable value object built with a fluent interface:

```php
use Marko\Search\Value\FilterOperator;
use Marko\Search\Value\SearchCriteria;
use Marko\Search\Value\SearchFilter;
use SortDirection;

$criteria = SearchCriteria::create('php tutorial')
    ->withFilter(new SearchFilter(
        'status',
        FilterOperator::Equals,
        'published',
    ))
    ->withFilter(new SearchFilter(
        'category',
        FilterOperator::In,
        ['php', 'backend'],
    ))
    ->withSort('created_at', SortDirection::Descending)
    ->withPage(2)
    ->withPerPage(10);
```

### Executing a Search

A search driver belongs to one table and one searchable, so `marko/search` binds no shared `SearchInterface`. Inject `SearchDriverFactoryInterface`, call `create()` with the table name and the searchable, then call `search()` on the driver it returns:

```php title="app/blog/src/Service/PostFinder.php"
<?php

declare(strict_types=1);

namespace App\Blog\Service;

use App\Blog\Entity\Post;
use Marko\Search\Contracts\SearchDriverFactoryInterface;
use Marko\Search\Value\SearchCriteria;
use Marko\Search\Value\SearchResult;

readonly class PostFinder
{
    public function __construct(
        private SearchDriverFactoryInterface $searchDriverFactory,
    ) {}

    public function find(
        string $query,
        SearchCriteria $criteria,
    ): SearchResult {
        $driver = $this->searchDriverFactory->create('posts', new Post());

        return $driver->search($query, $criteria);
    }
}
```

An application with one searchable can bind `SearchInterface` in its own `module.php` with a closure that calls the factory, and then inject `SearchInterface` directly:

```php title="app/shop/module.php"
<?php

declare(strict_types=1);

use App\Blog\Entity\Post;
use Marko\Core\Container\ContainerInterface;
use Marko\Search\Contracts\SearchDriverFactoryInterface;
use Marko\Search\Contracts\SearchInterface;

return [
    'bindings' => [
        SearchInterface::class => function (ContainerInterface $container): SearchInterface {
            return $container->get(SearchDriverFactoryInterface::class)
                ->create('posts', new Post());
        },
    ],
];
```

Requesting `SearchInterface` without such a binding throws `NoDriverException`, which points to the factory.

### Working with Results

`SearchResult` provides total count and pagination metadata:

```php
if ($result->isEmpty()) {
    // No results found
}

foreach ($result->items as $row) {
    echo $row['title'];
}

echo "Page {$result->page} of {$result->totalPages()}";
echo "Showing {$result->perPage} of {$result->total} total results";
```

### Filtering with All Operators

```php
use Marko\Search\Value\FilterOperator;
use Marko\Search\Value\SearchFilter;

// Exact match
new SearchFilter('status', FilterOperator::Equals, 'published');

// Exclude a value
new SearchFilter('status', FilterOperator::NotEquals, 'draft');

// Numeric comparisons
new SearchFilter('view_count', FilterOperator::GreaterThan, 100);
new SearchFilter('price', FilterOperator::LessThan, 50.00);

// Match against a list
new SearchFilter('category', FilterOperator::In, ['php', 'backend']);

// Partial match (pass the % wildcards yourself)
new SearchFilter('title', FilterOperator::Like, '%tutorial%');
```

An `In` filter with an empty list matches no rows. The `Like` filter's value is used as a pattern as-is, so build it in code rather than passing raw user input; the search query itself is always matched literally (see below).

### Search Terms and Pagination Limits

The search query is matched literally: `%`, `_` and the escape character `!` are escaped (with `ESCAPE '!'`, which every supported database spells the same way), so searching for `100%` finds rows containing `100%` rather than every row.

The page must be 1 or greater; `withPage(0)` throws `SearchException`. The per-page count is clamped to between 1 and `max_per_page`, and `SearchResult::$perPage` reports the clamped value. `search.max_per_page` must be 1 or more; if it is lower, the application throws `SearchException` at boot.

A page whose row offset, `(page - 1) * perPage`, is greater than `max_offset` (default 10000) throws `SearchException::pageBeyondMaxOffset()` before any SQL runs, because deep pages force the database to scan and discard every row before the page. Narrow the search with a more specific query or filters, or raise `max_offset`.

## Configuration

`config/search.php`:

```php
return [
    // DatabaseSearchDriver clamps SearchCriteria::$perPage to between 1 and this value.
    // Must be 1 or more; a lower value throws SearchException.
    'max_per_page' => 100,

    // The largest row offset ((page - 1) * perPage) a search may request.
    'max_offset' => 10000,
];
```

Your app's `config/search.php` is merged over this default, so set `max_offset` there only to change it.

## Customization

To use another engine, write a driver that implements `SearchInterface` and a factory that returns it. The shipped factory is a [fallback](/docs/concepts/dependency-injection/#fallbacks), so binding `SearchDriverFactoryInterface` replaces it, and call sites that inject `SearchDriverFactoryInterface` do not change:

```php title="module.php"
<?php

declare(strict_types=1);

use App\Search\Driver\MeilisearchDriverFactory;
use Marko\Search\Contracts\SearchDriverFactoryInterface;

return [
    'bindings' => [
        SearchDriverFactoryInterface::class => MeilisearchDriverFactory::class,
    ],
];
```

```php title="app/search/src/Driver/MeilisearchDriver.php"
<?php

declare(strict_types=1);

namespace App\Search\Driver;

use Marko\Search\Contracts\SearchableInterface;
use Marko\Search\Contracts\SearchInterface;
use Marko\Search\Value\SearchCriteria;
use Marko\Search\Value\SearchResult;

readonly class MeilisearchDriver implements SearchInterface
{
    public function __construct(
        private string $index,
        private SearchableInterface $searchable,
    ) {}

    public function search(
        string $query,
        SearchCriteria $criteria,
    ): SearchResult {
        // Meilisearch implementation
    }
}
```

```php title="app/search/src/Driver/MeilisearchDriverFactory.php"
<?php

declare(strict_types=1);

namespace App\Search\Driver;

use Marko\Search\Contracts\SearchableInterface;
use Marko\Search\Contracts\SearchDriverFactoryInterface;
use Marko\Search\Contracts\SearchInterface;

readonly class MeilisearchDriverFactory implements SearchDriverFactoryInterface
{
    public function create(
        string $tableName,
        SearchableInterface $searchable,
    ): SearchInterface {
        return new MeilisearchDriver($tableName, $searchable);
    }
}
```

An engine package binds `SearchDriverFactoryInterface` in its own `module.php`, in the same way. If two installed packages bind it at the same priority, the app fails at boot with `BindingConflictException` naming both. Bind the interface in an app module to choose one.

## API Reference

### SearchInterface

```php
use Marko\Search\Contracts\SearchInterface;
use Marko\Search\Value\SearchCriteria;
use Marko\Search\Value\SearchResult;

public function search(
    string $query,
    SearchCriteria $criteria,
): SearchResult;
```

### SearchDriverFactoryInterface

```php
use Marko\Search\Contracts\SearchableInterface;
use Marko\Search\Contracts\SearchDriverFactoryInterface;
use Marko\Search\Contracts\SearchInterface;

public function create(
    string $tableName,
    SearchableInterface $searchable,
): SearchInterface;
```

Bound to `DatabaseSearchDriverFactory` by `module.php`.

### SearchableInterface

```php
use Marko\Search\Contracts\SearchableInterface;

/** @return array<string, float> field => weight */
public function getSearchableFields(): array;
```

### FilterableInterface, SortableInterface, SelectableInterface

```php
use Marko\Search\Contracts\FilterableInterface;
use Marko\Search\Contracts\SelectableInterface;
use Marko\Search\Contracts\SortableInterface;

/** @return array<string> */
public function getFilterableFields(): array;   // FilterableInterface

/** @return array<string> */
public function getSortableFields(): array;     // SortableInterface

/** @return array<string> */
public function getSelectableFields(): array;   // SelectableInterface
```

### SearchConfig

A [typed config object](/docs/packages/config/#typed-config-objects) for the `search.*` keys, marked `#[ConfigSection('search')]`. It is a `readonly` class with public properties and one method:

```php
use Marko\Search\Config\SearchConfig;

public int $maxPerPage;                            // from search.max_per_page
public int $maxOffset;                             // from search.max_offset
public function clampPerPage(int $requested): int; // between 1 and $maxPerPage
```

A missing key, a value of the wrong type, and a `max_per_page` below 1 (`SearchException`) stop the boot.

### SearchCriteria

```php
use Marko\Search\Value\SearchCriteria;
use Marko\Search\Value\SearchFilter;
use SortDirection;

public static function create(string $query = ''): static;
public function withFilter(SearchFilter $filter): static;
public function withSort(
    string $field,
    SortDirection $direction = SortDirection::Ascending,
): static;
public function withPage(int $page): static;
public function withPerPage(int $perPage): static;

// Properties (readonly)
public string $query;
public array $filters;       // SearchFilter[]
public string $sortBy;
public SortDirection $sortDirection;
public int $page;
public int $perPage;
```

### SearchFilter

```php
use Marko\Search\Value\FilterOperator;
use Marko\Search\Value\SearchFilter;

public function __construct(
    public string $field,
    public FilterOperator $operator,
    public mixed $value,
);
```

### FilterOperator

| Case | Value | Description |
|---|---|---|
| `Equals` | `equals` | Exact match (`=`) |
| `NotEquals` | `not_equals` | Exclude value (`!=`) |
| `GreaterThan` | `greater_than` | Numeric greater than (`>`) |
| `LessThan` | `less_than` | Numeric less than (`<`) |
| `In` | `in` | Match any value in a list (`IN`) |
| `Like` | `like` | Partial string match (`LIKE`) |

### SearchResult

```php
use Marko\Search\Value\SearchResult;

public function __construct(
    public array $items,
    public int $total,
    public string $query,
    public int $page,
    public int $perPage,
);

public function totalPages(): int;
public function isEmpty(): bool;
```

### DatabaseSearchDriver

```php
use Marko\Database\Connection\ConnectionInterface;
use Marko\Search\Config\SearchConfig;
use Marko\Search\Contracts\SearchableInterface;
use Marko\Search\Driver\DatabaseSearchDriver;

public function __construct(
    private readonly ConnectionInterface $connection,
    private readonly string $tableName,
    private readonly SearchableInterface $searchable,
    private readonly SearchConfig $config,
);
```

Filter fields must be filterable and the sort column sortable, and each row returns only the selectable columns (see [Declaring Filterable, Sortable and Selectable Columns](#declaring-filterable-sortable-and-selectable-columns)). The table name, every searchable, selectable and filter field, and the sort column are quoted through `ConnectionInterface::quoteIdentifier()`, so columns named with reserved words (`key`, `group`, `order`) work on MySQL, MariaDB and PostgreSQL, and a mixed-case PostgreSQL column (`displayName`) is matched exactly instead of being folded to lower case. Each name must still be a plain identifier (letters, digits and underscores, not starting with a digit): anything else, such as `posts.title` or `id; DROP TABLE users`, throws `SearchException` before any SQL runs. The sort direction is a `SortDirection` enum, so it cannot hold any other value, and every search term and filter value is bound, never interpolated.

The driver uses `LIKE`, so searchable fields must be text columns; PostgreSQL has no `LIKE` on integer columns. Filterable and sortable columns can be any type.

### DatabaseSearchDriverFactory

```php
use Marko\Core\Container\ObjectFactoryInterface;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Search\Config\SearchConfig;
use Marko\Search\Driver\DatabaseSearchDriverFactory;

public function __construct(
    private ConnectionInterface $connection,
    private SearchConfig $config,
    private ObjectFactoryInterface $objectFactory,
);
```

Implements `SearchDriverFactoryInterface`. `create()` builds a `DatabaseSearchDriver` for the given table and searchable through the object factory, so a Preference on `DatabaseSearchDriver` applies.

### Exceptions

| Exception | Description |
|-----------|-------------|
| `NoDriverException` | Thrown when `SearchInterface` is requested and nothing binds it. The suggestion points to `SearchDriverFactoryInterface` |
| `SearchException` | Base exception for all search errors --- includes `getContext()` and `getSuggestion()` methods. Thrown for an invalid identifier, a filter on a column that is not filterable, a sort by a column that is not sortable, a page below 1, a page beyond `search.max_offset` (`pageBeyondMaxOffset()`), and a `search.max_per_page` below 1 (`invalidMaxPerPage()`) |
