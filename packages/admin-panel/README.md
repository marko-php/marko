# marko/admin-panel

Server-rendered admin panel UI — provides login, dashboard, and permission-filtered sidebar navigation out of the box.

## Installation

```bash
composer require marko/admin-panel
```

You also need a template package matching your view engine: `marko/admin-panel-latte` (for Latte) or `marko/admin-panel-twig` (for Twig), plus database, session and cache drivers. `marko/cache-file` and `marko/cache-redis` sign cached values, so they need `ENCRYPTION_KEY` set: run `marko encryption:key --write`. They need no encryption driver.

## Quick Example

```php title="app/admin/src/Service/LayoutHelper.php"
<?php

declare(strict_types=1);

namespace App\Admin\Service;

use Marko\AdminPanel\Menu\AdminMenuBuilderInterface;
use Marko\AdminAuth\Entity\AdminUserInterface;

class LayoutHelper
{
    public function __construct(
        private readonly AdminMenuBuilderInterface $adminMenuBuilder,
    ) {}

    public function getSidebar(
        AdminUserInterface $user,
        string $currentPath,
    ): array {
        return $this->adminMenuBuilder->build($user, $currentPath);
    }
}
```

## Documentation

Full usage, API reference, and examples: [marko/admin-panel](https://marko.build/docs/packages/admin-panel/)
