# marko/cache

Interfaces for caching --- defines how data is stored, retrieved, and expired, not how the backend works.

## Installation

```bash
composer require marko/cache
```

Note: You typically install a driver package (like `marko/cache-file`) which requires this automatically.

## Quick Example

```php
use Marko\Cache\Contracts\CacheInterface;
use Time\Duration;

class ProductService
{
    public function __construct(
        private CacheInterface $cache,
        private ProductRepository $productRepository,
    ) {}

    public function getProduct(int $id): Product
    {
        return $this->cache->remember(
            "product.$id",
            Duration::fromHours(1),
            fn (): Product => $this->productRepository->findOrFail($id),
        );
    }
}
```

## Documentation

Full usage, API reference, and examples: [marko/cache](https://marko.build/docs/packages/cache/)
