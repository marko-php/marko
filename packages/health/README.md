# marko/health

Production health monitoring --- exposes a `/health` endpoint with configurable checks for your load balancer and monitoring tools.

## Installation

```bash
composer require marko/health
```

## Quick Example

```php title="app/ops/src/Health/RedisHealthCheck.php"
<?php

declare(strict_types=1);

namespace App\Ops\Health;

use Marko\Health\Contracts\HealthCheckInterface;
use Marko\Health\Value\HealthResult;
use Marko\Health\Value\HealthStatus;

class RedisHealthCheck implements HealthCheckInterface
{
    public function getName(): string
    {
        return 'redis';
    }

    public function check(): HealthResult
    {
        return new HealthResult(
            $this->getName(),
            HealthStatus::Healthy,
            'Redis connection successful',
            [],
            0.001,
        );
    }
}
```

## Documentation

Full usage, API reference, and examples: [marko/health](https://marko.build/docs/packages/health/)
