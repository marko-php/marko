# marko/admin-auth

Admin authentication and role-based authorization---manages admin users, roles, permissions, and access control for the admin panel.

## Installation

```bash
composer require marko/admin-auth
marko db:migrate
```

`db:migrate` creates the admin-auth tables from the package's entities, and the token tables of `marko/authentication-database`, which this package requires. You also need a database driver, a session driver and, for login throttling, a cache driver.

## Quick Example

```php title="app/catalog/src/Controller/ProductController.php"
<?php

declare(strict_types=1);

namespace App\Catalog\Controller;

use Marko\AdminAuth\Attributes\RequiresPermission;
use Marko\AdminAuth\Middleware\AdminAuthMiddleware;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Middleware;
use Marko\Routing\Http\Response;

class ProductController
{
    #[Get('/admin/catalog/products')]
    #[Middleware(AdminAuthMiddleware::class)]
    #[RequiresPermission(permission: 'catalog.products.view')]
    public function index(): Response
    {
        // Only admin users with 'catalog.products.view' permission
    }
}
```

## Documentation

Full usage, API reference, and examples: [marko/admin-auth](https://marko.build/docs/packages/admin-auth/)
