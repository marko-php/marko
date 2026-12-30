---
title: marko/docs
description: Documentation search contract — the interface for querying Marko documentation, with interchangeable drivers.
---

Documentation search contract for Marko — defines the interface for querying Marko documentation, with interchangeable driver implementations. `marko/docs` ships **no search implementation**; it defines `DocsSearchInterface` and the value objects that drivers return. Install a driver to get a working search backend.

**This package defines a contract only.** Install a driver for implementation:

- `marko/docs-fts` — lightweight lexical search (SQLite FTS5)

A driver implements `DocsSearchInterface`, so an app depends on the contract and stays decoupled from the backend.

## Installation

Install a driver (which pulls in this contract automatically):

```bash
composer require marko/docs-fts
```

Or install the contract alone if you are building a custom driver:

```bash
composer require marko/docs
```

## Usage

Type-hint `DocsSearchInterface` and let the installed driver handle the backend:

```php title="app/web/src/Controller/DocsController.php"
<?php

declare(strict_types=1);

namespace App\Web\Controller;

use Marko\Docs\Contract\DocsSearchInterface;
use Marko\Docs\ValueObject\DocsQuery;

class DocsController
{
    public function __construct(
        private DocsSearchInterface $docs,
    ) {}

    public function search(string $term): array
    {
        // Returns list<DocsResult>
        return $this->docs->search(new DocsQuery($term, 10));
    }
}
```

## Customization

Implement `DocsSearchInterface` and bind your implementation in the `module.php` of an app module. The binding replaces an installed driver, and it also works when no driver is installed:

```php title="module.php"
<?php

declare(strict_types=1);

use App\Web\Docs\MyDocsSearch;
use Marko\Docs\Contract\DocsSearchInterface;

return [
    'bindings' => [
        DocsSearchInterface::class => MyDocsSearch::class,
    ],
];
```

```php title="app/web/src/Docs/MyDocsSearch.php"
<?php

declare(strict_types=1);

namespace App\Web\Docs;

use Marko\Docs\Contract\DocsSearchInterface;
use Marko\Docs\ValueObject\DocsPage;
use Marko\Docs\ValueObject\DocsQuery;

class MyDocsSearch implements DocsSearchInterface
{
    public function search(DocsQuery $query): array { /* ... */ }
    public function getPage(string $id): DocsPage { /* ... */ }
    public function listNav(): array { /* ... */ }
    public function driverName(): string { return 'custom'; }
}
```

## API Reference

### `DocsSearchInterface`

| Method | Returns | Description |
|--------|---------|-------------|
| `search(DocsQuery $query)` | `list<DocsResult>` | Run a search; throws `DocsException` on failure |
| `getPage(string $id)` | `DocsPage` | Fetch a single page by id |
| `listNav()` | `list<DocsNavEntry>` | The documentation navigation tree |
| `driverName()` | `string` | Identifier of the active driver (e.g. `docs-fts`) |

### Value objects

- **`DocsQuery`** — `query: string`, `limit: int = 10`. `DocsQuery::MIN_LIMIT` (1) and `DocsQuery::MAX_LIMIT` (50) bound the limit; drivers clamp it to that range
- **`DocsResult`** — `pageId: string`, `title: string`, `excerpt: string`, `score: float`
- **`DocsPage`** — `id: string`, `title: string`, `content: string`, `path: string`
- **`DocsNavEntry`** — `id: string`, `title: string`, `path: string`, `depth: int = 0`

## Related Packages

- [`marko/docs-fts`](/docs/packages/docs-fts/) — lexical search driver
- `marko/docs-markdown` — the canonical documentation content the driver indexes
