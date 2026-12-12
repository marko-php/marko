# marko/queue-database

Database queue driver — stores and processes jobs in SQL tables with transaction-safe polling and failed job persistence.

## Installation

```bash
composer require marko/queue-database
```

You also need a database driver, such as `marko/database-pgsql` or `marko/database-mysql`, and a log handler, such as `marko/log-file`. Then run `marko db:migrate` to create the `jobs` and `failed_jobs` tables from the entities the package ships.

## Quick Example

```php
use Marko\Queue\QueueInterface;
use Time\Duration;

public function __construct(
    private readonly QueueInterface $queue,
) {}

public function enqueue(int $orderId): void
{
    $this->queue->push(new ProcessOrder($orderId));

    // Delay by 5 minutes
    $this->queue->later(Duration::fromMinutes(5), new SendFollowUp($orderId));
}
```

## Documentation

Full usage, API reference, and examples: [marko/queue-database](https://marko.build/docs/packages/queue-database/)
