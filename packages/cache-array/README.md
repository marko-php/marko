# marko/cache-array

In-memory cache driver — stores data for the life of the PHP process with zero I/O overhead.

## Installation

```bash
composer require marko/cache-array
```

## Quick Example

```php title="app/web/src/Service/ExpensiveService.php"
<?php

declare(strict_types=1);

namespace App\Web\Service;

use Marko\Cache\Contracts\CacheInterface;

class ExpensiveService
{
    public function __construct(
        private CacheInterface $cache,
    ) {}

    public function compute(string $key): array
    {
        if ($this->cache->has($key)) {
            return $this->cache->get($key);
        }

        $result = $this->doExpensiveWork($key);
        $this->cache->set($key, $result);

        return $result;
    }
}
```

## Documentation

Full usage, API reference, and examples: [marko/cache-array](https://marko.build/docs/packages/cache-array/)
