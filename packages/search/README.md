# marko/search

Generic search abstraction--add text search to any entity with a database driver included, and write your own driver for an engine such as Elasticsearch, Meilisearch, or Typesense.

## Installation

```bash
composer require marko/search
```

The included driver needs a Marko database driver, such as `marko/database-pgsql`.

## Quick Example

```php
use Marko\Search\Driver\DatabaseSearchDriver;
use Marko\Search\Value\SearchCriteria;
use SortDirection;

// Post implements SearchableInterface (and SortableInterface to allow sorting by created_at)
$driver = new DatabaseSearchDriver(
    connection: $connection,
    tableName: 'posts',
    searchable: new Post(),
    config: $searchConfig,
);

$result = $driver->search(
    query: 'php tutorial',
    criteria: SearchCriteria::create('php tutorial')
        ->withSort('created_at', SortDirection::Descending)
        ->withPage(1)
        ->withPerPage(10),
);
```

## Documentation

Full usage, API reference, and examples: [marko/search](https://marko.build/docs/packages/search/)
