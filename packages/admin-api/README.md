# marko/admin-api

Admin REST API --- exposes admin sections, menu items, and current user data as JSON endpoints for headless or SPA-based admin clients.

## Installation

```bash
composer require marko/admin-api
```

Requires `marko/admin` and `marko/admin-auth`.

## Quick Example

```php title="app/shop/src/Controller/OrderApiController.php"
<?php

declare(strict_types=1);

namespace App\Shop\Controller;

use Marko\AdminApi\ApiResponse;
use Marko\AdminAuth\Middleware\AdminAuthMiddleware;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Middleware;
use Marko\Routing\Http\Response;

#[Middleware(AdminAuthMiddleware::class)]
class OrderApiController
{
    #[Get('/admin/api/v1/orders')]
    public function index(): Response
    {
        return ApiResponse::paginated(
            $orders,
            1,
            20,
            150,
        );
    }
}
```

## Documentation

Full usage, API reference, and examples: [marko/admin-api](https://marko.build/docs/packages/admin-api/)
