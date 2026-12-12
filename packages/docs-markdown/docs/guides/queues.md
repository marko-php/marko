---
title: Queues
description: Process jobs in the background with pluggable queue backends.
---

Marko's queue system lets you defer work to background processes. Jobs are dispatched through `QueueInterface` and processed by a worker, with pluggable backends for different environments.

## Setup

```bash
# Database-backed queue
composer require marko/queue marko/queue-database

# RabbitMQ queue
composer require marko/queue marko/queue-rabbitmq
```

The database queue uses your app's database, so it also needs a [database driver and connection](/docs/guides/database/#setup). Run `marko db:migrate` to create its `jobs` and `failed_jobs` tables.

Job payloads are signed, so set an encryption key in `.env`. Generate one with `php -r 'echo base64_encode(random_bytes(32));'`:

```bash title=".env"
ENCRYPTION_KEY=your-generated-key
```

## Creating Jobs

```php title="app/blog/src/Job/SendWelcomeEmail.php"
<?php

declare(strict_types=1);

namespace App\Blog\Job;

use Marko\Mail\Contracts\MailerInterface;
use Marko\Mail\Message;
use Marko\Queue\Job;

class SendWelcomeEmail extends Job
{
    public function __construct(
        private readonly string $email,
        private readonly string $name,
    ) {}

    public function handle(MailerInterface $mailer): void
    {
        // Send the email — this runs in the background
        $mailer->send(
            Message::create()
                ->to($this->email)
                ->from('hello@example.com')
                ->subject("Welcome, $this->name")
                ->text('Thanks for signing up.'),
        );
    }
}
```

The job holds only its own data. Type-hint the services it needs, such as `MailerInterface`, on `handle()` and the container passes them in for each run. See [Jobs That Need Container Services](/docs/packages/queue/#jobs-that-need-container-services).

## Dispatching Jobs

```php title="app/blog/src/Service/RegistrationService.php"
<?php

declare(strict_types=1);

namespace App\Blog\Service;

use App\Blog\Job\SendWelcomeEmail;
use Marko\Queue\QueueInterface;

readonly class RegistrationService
{
    public function __construct(
        private QueueInterface $queue,
    ) {}

    public function register(
        string $email,
        string $name,
    ): void {
        // ... create user

        $this->queue->push(new SendWelcomeEmail(
            email: $email,
            name: $name,
        ));
    }
}
```

## Processing Jobs

```bash
marko queue:work
```

To keep urgent jobs ahead of bulk work, list queues in priority order. The worker drains `high` before it touches `default`:

```bash
marko queue:work --queue=high,default
```

Failed jobs are retried after a backoff delay that you can set per job or in `config/queue.php`. See [Retry Backoff](/docs/packages/queue/#retry-backoff).

## Available Backends

| Package | Backend | Best For |
|---|---|---|
| `marko/queue-sync` | Synchronous (inline) | Development, testing |
| `marko/queue-database` | Database table | Small apps, getting started |
| `marko/queue-redis` | Redis | Production, apps already running Redis |
| `marko/queue-rabbitmq` | RabbitMQ | Production, high throughput |

## Next Steps

- [Mail](/docs/guides/mail/) — queue email sending
- [Error Handling](/docs/guides/error-handling/) — handle failed jobs
- [Queue package reference](/docs/packages/queue/) — full API details
