---
title: marko/queue-rabbitmq
description: RabbitMQ queue driver — processes jobs through AMQP with persistent messages, exchange routing, and delayed delivery.
---

RabbitMQ queue driver --- processes jobs through AMQP with persistent messages, exchange routing, and delayed delivery. Jobs are published as persistent AMQP messages through configurable exchanges (direct, fanout, topic, or headers). Delayed jobs use dead-letter exchanges for timed redelivery. Failed jobs are stored in a dedicated RabbitMQ queue for inspection and retry. Requires a running RabbitMQ server and the `php-amqplib/php-amqplib` package.

Implements `QueueInterface` and `FailedJobRepositoryInterface` from [`marko/queue`](/docs/packages/queue/).

## Installation

```bash
composer require marko/queue-rabbitmq
```

This automatically installs `marko/queue` and `php-amqplib/php-amqplib`. A non-empty `encryption.key` (via [`marko/encryption`](/docs/packages/encryption/)) is also required because job payloads are HMAC-signed --- see [`marko/queue`](/docs/packages/queue/) for details.

## Configuration

Installing the package binds `QueueInterface`, `FailedJobRepositoryInterface`, a shared `RabbitmqConnection` and the `ExchangeConfig` from `config/queue-rabbitmq.php`. No hand-written bindings are needed. Set the environment variables, or override the file in your app:

```php title="config/queue-rabbitmq.php"
<?php

declare(strict_types=1);

use Marko\Config\Env;
use Marko\Config\Range;

return [
    'host' => Env::string('RABBITMQ_HOST', 'localhost'),
    'port' => Env::int('RABBITMQ_PORT', 5672, Range::between(1, 65535)),
    'user' => Env::string('RABBITMQ_USER', 'guest'),
    'password' => Env::string('RABBITMQ_PASSWORD', 'guest'),
    'vhost' => Env::string('RABBITMQ_VHOST', '/'),
    // Any array (even empty) enables TLS with verify_peer and verify_peer_name on, e.g. ['cafile' => '/path/ca.pem']; null for plain TCP
    'tls' => null,
    'exchange' => [
        'name' => Env::string('RABBITMQ_EXCHANGE', 'marko'),
        'type' => Env::string('RABBITMQ_EXCHANGE_TYPE', 'direct'),
        'durable' => true,
        'auto_delete' => false,
    ],
];
```

| Key | Env var | Default | Description |
|---|---|---|---|
| `host` | `RABBITMQ_HOST` | `localhost` | RabbitMQ server host |
| `port` | `RABBITMQ_PORT` | `5672` | AMQP port (usually `5671` with TLS) |
| `user` | `RABBITMQ_USER` | `guest` | AMQP user |
| `password` | `RABBITMQ_PASSWORD` | `guest` | AMQP password |
| `vhost` | `RABBITMQ_VHOST` | `/` | Virtual host |
| `tls` | --- | `null` | Any array, even an empty one, means TLS with `verify_peer` and `verify_peer_name` on (options you set explicitly win). `null` means plain TCP |
| `exchange.name` | `RABBITMQ_EXCHANGE` | `marko` | Exchange that jobs are published to |
| `exchange.type` | `RABBITMQ_EXCHANGE_TYPE` | `direct` | One of `direct`, `fanout`, `topic`, `headers` |
| `exchange.durable` | --- | `true` | Whether the exchange survives a broker restart |
| `exchange.auto_delete` | --- | `false` | Whether the exchange is deleted when no queues are bound |

The default queue name comes from `queue.queue` in [`marko/queue`](/docs/packages/queue/).

To enable TLS, set `tls` to an array. Peer and host name verification are on by default; add SSL context options as needed:

```php title="config/queue-rabbitmq.php"
<?php

declare(strict_types=1);

return [
    // ...
    'port' => 5671,
    'tls' => [
        'cafile' => '/path/to/ca.pem',
    ],
];
```

### Upgrade note

`'tls' => []` used to connect in plaintext. Any `tls` array, even an empty one, now uses TLS with peer verification, so a broker on the plain port (`5672`) needs `'tls' => null`.

### Credentials

The shipped `guest`/`guest` credentials only work against a broker on this machine. `RabbitmqConnection` throws a `RabbitmqException` when it is built with `guest`/`guest` and a host that is not loopback (`localhost`, `127.0.0.0/8` or `::1`). That includes a Docker Compose service name such as `rabbitmq`. RabbitMQ itself refuses `guest` from remote clients by default, so a broker that accepts it has had that protection switched off. Create a dedicated user and set `RABBITMQ_USER` and `RABBITMQ_PASSWORD`:

```bash
rabbitmqctl add_user app 'a-long-random-password'
rabbitmqctl set_permissions -p / app '.*' '.*' '.*'
```

A user with restricted `configure` permissions must be allowed to declare everything the driver creates: the exchange, your queues, their delay queues `{queue}_delay_*`, and `failed_jobs`. Permission patterns are regular expressions, so for the `marko` exchange and the `default` queue:

```bash
rabbitmqctl set_permissions -p / app '^(marko|default|default_delay_.*|failed_jobs)$' '.*' '.*'
```

Use `tls` for any broker reached over a network.

For `direct` and `topic` exchanges, the queue name is used as the routing key. `fanout` and `headers` exchanges use an empty routing key.

The connection opens on the first call to `channel()`. Credentials are checked earlier, when the connection is built. If the broker refuses it, a `RabbitmqException` names the host and port and points back to this config file. An unknown `exchange.type` also throws `RabbitmqException`, listing the valid types.

### Customization

To change how the AMQP connection is made, extend `RabbitmqConnection` with a Preference and override `createConnection()`, for example to turn on heartbeats:

```php title="app/shop/src/Queue/HeartbeatRabbitmqConnection.php"
<?php

declare(strict_types=1);

namespace App\Shop\Queue;

use Marko\Core\Attributes\Preference;
use Marko\Queue\Rabbitmq\RabbitmqConnection;
use PhpAmqpLib\Connection\AbstractConnection;
use PhpAmqpLib\Connection\AMQPStreamConnection;

#[Preference(replaces: RabbitmqConnection::class)]
class HeartbeatRabbitmqConnection extends RabbitmqConnection
{
    protected function createConnection(): AbstractConnection
    {
        return new AMQPStreamConnection(
            $this->host,
            $this->port,
            $this->user,
            $this->password,
            $this->vhost,
            // At least twice the heartbeat, or php-amqplib throws
            read_write_timeout: 60,
            context: $this->buildSslContext(),
            heartbeat: 30,
        );
    }
}
```

The replacement gets the same `queue-rabbitmq` config as `RabbitmqConnection`.

If your replacement has its own constructor, keep the configured parameter names (`host`, `port`, `user`, `password`, `vhost`, `tlsOptions`), or boot fails with an `ArgumentException`. Mark `$password` with `#[SensitiveParameter]`, because PHP does not inherit the attribute.

## Usage

### Dispatching Jobs

Use `QueueInterface` as usual --- the RabbitMQ driver handles persistent message publishing and dead-letter routing transparently:

```php title="app/shop/src/Service/OrderProcessor.php"
<?php

declare(strict_types=1);

namespace App\Shop\Service;

use App\Shop\Job\ProcessPayment;
use App\Shop\Job\SendReceipt;
use Marko\Queue\QueueInterface;
use Time\Duration;

readonly class OrderProcessor
{
    public function __construct(
        private QueueInterface $queue,
    ) {}

    public function dispatch(int $orderId): void
    {
        $this->queue->push(new ProcessPayment($orderId));

        // Delay by 30 seconds using dead-letter exchange
        $this->queue->later(
            Duration::fromSeconds(30),
            new SendReceipt($orderId),
        );
    }
}
```

Delays are a `Duration`. RabbitMQ keeps milliseconds, so unlike the database and Redis drivers it does not round up to whole seconds. A zero `Duration` means no delay and a negative one throws. The longest delay is 10 years minus one minute.

### Delay Queues

Each delayed job goes to a delay queue for its queue and delay length, named `{queue}_delay_{milliseconds}`. When the delay has passed, RabbitMQ dead-letters the job into the real queue. Delay queues are always classic queues.

A delay queue removes itself one minute after its delay has passed since the last job was put on it. An app that uses many different delays gets that many short-lived queues.

Coming from 0.16? See [Before You Deploy](/docs/guides/upgrading/0-17/#before-you-deploy) in the upgrade guide for the old `{queue}_delay` queues.

## API Reference

### RabbitmqQueue

Job ids come from the injected [`JobIdGenerator`](/docs/packages/queue/#jobidgenerator) (an optional last constructor argument; the module passes the container's).

| Method | Description |
|---|---|
| `push(JobInterface $job, ?string $queue = null): PushResult` | Publish a job as a persistent AMQP message, returning a pushed `PushResult` with the job ID |
| `later(Duration $delay, JobInterface $job, ?string $queue = null): PushResult` | Publish a delayed job via a dead-letter exchange --- `$delay` is kept in milliseconds |
| `pop(?string $queue = null, bool $block = false): ?JobInterface` | Consume the next valid message from the queue, or `null` if empty (never blocks; `$block` is ignored) --- rejects messages it can't decode (see [Malformed Messages](#malformed-messages)) |
| `size(?string $queue = null): int` | Return the number of messages in the queue |
| `clear(?string $queue = null): int` | Purge all messages from the queue, returning the count removed |
| `delete(string $jobId): bool` | Acknowledge a consumed message by job ID |
| `release(JobInterface $job, ?Duration $delay = null): bool` | Republish the given job with its current state (attempts, exceptions, retry deadline), optionally delayed via dead-letter exchange, wait for the broker to confirm it, then acknowledge the original message. Returns `false` when the job was not popped by this queue |

#### Malformed Messages

`pop()` rejects a message without requeueing it (`basic_reject`, `requeue: false`) when its HMAC signature doesn't match, its `job_id` header is missing, or its payload isn't a serialized job. The rejection is written to PHP's error log (STDERR for a CLI worker) with the queue, delivery tag and reason, and `pop()` moves on to the next message. One bad message --- a tampered payload, or a job signed with a key that is no longer listed in `ENCRYPTION_PREVIOUS_KEYS` --- can't crash every worker in turn.

A rejected message is dropped unless the queue has a dead-letter exchange. To keep rejected messages for inspection, add a RabbitMQ policy that dead-letters them, for example:

```bash
rabbitmqctl set_policy marko-dlx "^default$" '{"dead-letter-exchange":"marko-dead-letter"}' --apply-to queues
```

An empty `encryption.key`, or a malformed entry in `encryption.previous_keys`, is a configuration error, not a bad message: `pop()` throws `SerializationException` before it takes a message, so no job is dropped because of the key. A job signed with a listed previous key runs. See [Rotating the Key](/docs/packages/encryption/#rotating-the-key).

#### Release and Publisher Confirms

`release()` puts the channel into publisher-confirm mode the first time it runs, publishes the retry, and waits up to 10 seconds for the broker to confirm it before it acknowledges the original message. A crash between the two steps can deliver the job twice, but never loses it. If the broker nacks the retry, the original message is requeued and `release()` throws `RabbitmqException`.

Constructor (the container autowires the connection and exchange config, and the module's `arguments` entry supplies `defaultQueue` from `queue.queue`):

```php
use Marko\Queue\Rabbitmq\RabbitmqQueue;

$rabbitmqQueue = new RabbitmqQueue(
    $rabbitmqConnection,
    $exchangeConfig,
    $jobEnvelope,
    'default',
);
```

### RabbitmqConnection

| Method | Description |
|---|---|
| `__construct(string $host, int $port, string $user, string $password, string $vhost, ?array $tlsOptions)` | Create a connection --- defaults: host `localhost`, port `5672`, user `guest`, password `guest`, vhost `/`, no TLS. Throws `RabbitmqException` for `guest`/`guest` on a non-loopback host |
| `channel(): AMQPChannel` | Get the AMQP channel --- connected on first call; throws `RabbitmqException` if the connection fails |
| `disconnect(): void` | Disconnect and release the channel and connection |
| `isConnected(): bool` | Check whether the connection is currently active |

### RabbitmqFailedJobRepository

Stores failed jobs in a dedicated `failed_jobs` RabbitMQ queue as JSON messages with persistent delivery.

Reads fetch every message without acknowledging it, then requeue them all with `basic_nack(requeue: true)`. Nothing is acknowledged until the read is done, so an error partway through (such as a corrupt record) or a crashed process leaves every failed job on the queue.

| Method | Description |
|---|---|
| `store(FailedJob $failedJob): void` | Publish a failed job record to the failed jobs queue |
| `all(): array` | Retrieve all failed jobs without removing them |
| `find(string $id): ?FailedJob` | Find a specific failed job by ID |
| `delete(string $id): bool` | Acknowledge and remove the matching failed job, requeueing the rest |
| `clear(): int` | Purge all failed jobs, returning the count removed |
| `count(): int` | Return the number of failed jobs |

### ExchangeConfig

```php
<?php

declare(strict_types=1);

namespace Marko\Queue\Rabbitmq\Exchange;

use Marko\Queue\Rabbitmq\Exchange\ExchangeType;

readonly class ExchangeConfig
{
    public function __construct(
        public string $name,
        public ExchangeType $type,
        public bool $durable = true,
        public bool $autoDelete = false,
        /** @var array<string, mixed> */
        public array $arguments = [],
    ) {}
}
```

### ExchangeType

```php
<?php

declare(strict_types=1);

namespace Marko\Queue\Rabbitmq\Exchange;

enum ExchangeType: string
{
    case Direct = 'direct';
    case Fanout = 'fanout';
    case Topic = 'topic';
    case Headers = 'headers';
}
```
