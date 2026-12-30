# marko/inertia-vue

Vue 3 companion for `marko/inertia` - configuration defaults and a frontend marker binding for Vue.

## Installation

```bash
composer require marko/inertia-vue
```

## Quick Example

```php title="app/web/src/Controller/DashboardController.php"
<?php

declare(strict_types=1);

namespace App\Web\Controller;

use Marko\Inertia\Inertia;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;

class DashboardController
{
    public function __construct(
        private readonly Inertia $inertia,
    ) {}

    public function index(Request $request): Response
    {
        return $this->inertia->render(
            $request,
            'Dashboard',
        );
    }
}
```

## Documentation

Full usage, API reference, and examples: [marko/inertia-vue](https://marko.build/docs/packages/inertia-vue/)
