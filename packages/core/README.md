# Marko Core

The foundation of Marko---provides dependency injection, modules, plugins, events, and preferences so you can extend any class without modifying its source.

## Installation

```bash
composer require marko/core
```

Most applications install this via `marko/framework`.

## Quick Example

```php title="app/web/src/Service/MyService.php"
<?php

declare(strict_types=1);

namespace App\Web\Service;

use Marko\Core\Attributes\Preference;
use Vendor\Package\OriginalService;

#[Preference(replaces: OriginalService::class)]
class MyService extends OriginalService
{
    public function doSomething(): string
    {
        return 'custom behavior';
    }
}
```

## Documentation

Full usage, API reference, and examples: [marko/core](https://marko.build/docs/packages/core/)
