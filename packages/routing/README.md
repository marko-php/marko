# Marko Routing

Attribute-based routing with automatic conflict detection---define routes on controller methods, not in separate files.

## Installation

```bash
composer require marko/routing
```

## Quick Example

```php title="app/catalog/src/Controller/ProductController.php"
<?php

declare(strict_types=1);

namespace App\Catalog\Controller;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Post;
use Marko\Routing\Attributes\RoutePrefix;
use Marko\Routing\Exceptions\HttpException;
use Marko\Routing\Http\Response;

#[RoutePrefix('/shop', namePrefix: 'shop.')]
class ProductController
{
    #[Get('/products', name: 'products.index')]
    public function index(): Response
    {
        return new Response('Product list');
    }

    #[Get('/products/{id:\d+}', name: 'products.show')] // $urlGenerator->route('shop.products.show', ['id' => 7])
    public function show(int $id): Response
    {
        if ($id > 1000) {
            throw HttpException::notFound('Product not found.'); // 404, JSON or HTML
        }

        return new Response("Product $id");
    }

    #[Post('/products')]
    public function store(): Response
    {
        return new Response('Created', 201);
    }
}
```

## Documentation

Full usage, API reference, and examples: [marko/routing](https://marko.build/docs/packages/routing/)
