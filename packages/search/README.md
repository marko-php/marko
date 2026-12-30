# marko/search

Generic search abstraction--add text search to any entity with a database driver included, and write your own driver for an engine such as Elasticsearch, Meilisearch, or Typesense.

## Installation

```bash
composer require marko/search
```

The included driver needs a Marko database driver, such as `marko/database-pgsql`.

## Quick Example

```php title="app/blog/src/Service/PostFinder.php"
<?php

declare(strict_types=1);

namespace App\Blog\Service;

use App\Blog\Entity\Post;
use Marko\Search\Contracts\SearchDriverFactoryInterface;
use Marko\Search\Value\SearchCriteria;
use Marko\Search\Value\SearchResult;
use SortDirection;

readonly class PostFinder
{
    public function __construct(
        private SearchDriverFactoryInterface $searchDriverFactory,
    ) {}

    public function find(): SearchResult
    {
        // Post implements SearchableInterface (and SortableInterface to allow sorting by created_at)
        $driver = $this->searchDriverFactory->create('posts', new Post());

        return $driver->search(
            'php tutorial',
            SearchCriteria::create('php tutorial')
                ->withSort('created_at', SortDirection::Descending)
                ->withPage(1)
                ->withPerPage(10),
        );
    }
}
```

## Documentation

Full usage, API reference, and examples: [marko/search](https://marko.build/docs/packages/search/)
