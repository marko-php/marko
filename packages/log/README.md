# marko/log

Logging contracts, the shared logger and formatters -- define how your application logs messages without coupling to a storage backend.

## Installation

```bash
composer require marko/log
```

Note: You also need a handler package such as `marko/log-file` or `marko/log-stream`.

## Quick Example

```php title="app/shop/src/Service/OrderService.php"
<?php

declare(strict_types=1);

namespace App\Shop\Service;

use Marko\Log\Contracts\LoggerInterface;

class OrderService
{
    public function __construct(
        private LoggerInterface $logger,
    ) {}

    public function placeOrder(int $orderId): void
    {
        $this->logger->info('Order placed', ['order_id' => $orderId]);
    }
}
```

## Documentation

Full usage, API reference, and examples: [marko/log](https://marko.build/docs/packages/log/)
