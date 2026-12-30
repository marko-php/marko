---
title: marko/pubsub-pgsql
description: PostgreSQL pub/sub driver — real-time messaging via LISTEN/NOTIFY using the database you already have.
---

Zero-infrastructure pub/sub via PostgreSQL LISTEN/NOTIFY --- real-time messaging using the database you already have, no Redis required. Provides `PgSqlPublisher` and `PgSqlSubscriber`, implementing the `PublisherInterface` and `SubscriberInterface` contracts from [`marko/pubsub`](/docs/packages/pubsub/). Uses PostgreSQL's built-in `NOTIFY`/`LISTEN` commands, delivered over an async connection via `amphp/postgres`. No additional infrastructure is required beyond your existing database.

Installing this package binds `PublisherInterface` and `SubscriberInterface` to the PostgreSQL driver automatically.

:::note
Pattern subscriptions are not supported by the PostgreSQL driver. Use `marko/pubsub-redis` if you need glob-style channel matching.
:::

## Installation

```bash
composer require marko/pubsub-pgsql
```

This automatically installs `marko/pubsub` and `amphp/postgres`. To use the `pubsub:listen` command, also install [`marko/amphp`](/docs/packages/amphp/).

## Configuration

Set environment variables or publish the config file:

```bash
PUBSUB_PGSQL_HOST=127.0.0.1
PUBSUB_PGSQL_PORT=5432
PUBSUB_PGSQL_USER=app
PUBSUB_PGSQL_PASSWORD=secret
PUBSUB_PGSQL_DATABASE=app
PUBSUB_PGSQL_SSLMODE=verify-full
PUBSUB_PREFIX=marko_
```

`PUBSUB_PGSQL_USER`, `PUBSUB_PGSQL_PASSWORD` and `PUBSUB_PGSQL_DATABASE` may be left unset, for example with peer or trust authentication, which needs no password. An unset or empty value is not sent to libpq, which then uses its own defaults.

`PUBSUB_PGSQL_SSLMODE` (config key `pubsub-pgsql.sslmode`) is passed to libpq as `sslmode`: one of `disable`, `allow`, `prefer`, `require`, `verify-ca` or `verify-full`. Any other value throws `PubSubException`. Use `verify-full` for any server reached over a network: it encrypts the connection and checks that the server certificate is valid for the host. Left unset, libpq uses `prefer`, which falls back to plain text when the server (or an attacker in between) does not offer TLS. `require` encrypts but does not check who is on the other end. With `verify-ca` or `verify-full`, libpq reads the CA from `~/.postgresql/root.crt`, or from the `PGSSLROOTCERT` environment variable.

## Connection Failures

When PostgreSQL cannot be reached, both `publish()` and `subscribe()` throw `PubSubException::connectionFailed()`. The context names the host and port, and the original error is the previous exception.

Before the real connection, the driver opens and closes one short extra connection. It does this once per connection, not for each publish or subscribe. Newer versions of the Postgres client library (libpq) close their socket when a connect is refused, which breaks the event loop instead of reporting the error. This was seen with libpq 17 and 19, but not with libpq 15. As a result, the first connection briefly blocks the event loop, for up to 2 seconds per address when the server does not answer.

:::note
On macOS, use `127.0.0.1` as the host, not `localhost`. When a name has two addresses and the server listens on only one, the Postgres client library can hang there.
:::

## Usage

### Publishing

Inject `PublisherInterface` --- the PostgreSQL driver issues `NOTIFY` automatically:

```php title="app/shop/src/Service/OrderService.php"
<?php

declare(strict_types=1);

namespace App\Shop\Service;

use App\Shop\Entity\Order;
use Marko\PubSub\Message;
use Marko\PubSub\PublisherInterface;

class OrderService
{
    public function __construct(
        private PublisherInterface $publisher,
    ) {}

    public function placeOrder(Order $order): void
    {
        // ... persist the order ...

        $this->publisher->publish(
            'orders',
            new Message(
                'orders',
                json_encode(['id' => $order->id, 'status' => 'placed']),
            ),
        );
    }
}
```

### Subscribing

Inject `SubscriberInterface` and iterate the `Subscription`:

```php title="app/shop/src/Service/OrderListener.php"
<?php

declare(strict_types=1);

namespace App\Shop\Service;

use Marko\PubSub\SubscriberInterface;

class OrderListener
{
    public function __construct(
        private SubscriberInterface $subscriber,
    ) {}

    public function listen(): void
    {
        $subscription = $this->subscriber->subscribe('orders');

        foreach ($subscription as $message) {
            $data = json_decode($message->payload, true);
            // handle order ...
        }
    }
}
```

Or let [`marko/amphp`](/docs/packages/amphp/#starting-the-subscriber-process) run the loop. Its `pubsub:listen` command subscribes to the channels in `AMPHP_CHANNELS` and passes each message to the `MessageHandlerInterface` you bind:

```bash
AMPHP_CHANNELS=orders marko pubsub:listen
```

### Subscribing to Multiple Channels

Pass multiple channel names to subscribe to all of them in a single call:

```php
$subscription = $this->subscriber->subscribe('orders', 'shipments', 'returns');

foreach ($subscription as $message) {
    // $message->channel tells you which channel delivered the message
}
```

### SSE Integration

Combine with `marko/sse` to push database notifications to the browser:

```php
use Marko\PubSub\SubscriberInterface;
use Marko\Routing\Attributes\Get;
use Marko\Sse\SseStream;
use Marko\Sse\StreamingResponse;
use Time\Duration;

#[Get('/orders/stream')]
public function stream(): StreamingResponse
{
    $subscription = $this->subscriber->subscribe('orders');

    $stream = new SseStream(
        subscription: $subscription,
        timeout: Duration::fromMinutes(5),
    );

    return new StreamingResponse($stream);
}
```

## Customization

Override the PostgreSQL connection by extending `PgSqlPubSubConnection` with a Preference, for example to set an application name:

```php title="app/web/src/PubSub/NamedPgSqlPubSubConnection.php"
<?php

declare(strict_types=1);

namespace App\Web\PubSub;

use Amp\Postgres\PostgresConfig;
use Marko\Core\Attributes\Preference;
use Marko\PubSub\PgSql\PgSqlPubSubConnection;

#[Preference(replaces: PgSqlPubSubConnection::class)]
class NamedPgSqlPubSubConnection extends PgSqlPubSubConnection
{
    protected function createConfig(): PostgresConfig
    {
        return parent::createConfig()->withApplicationName('orders-worker');
    }
}
```

The replacement gets the same `pubsub-pgsql` config as `PgSqlPubSubConnection`.

If your replacement has its own constructor, keep the configured parameter names (`host`, `port`, `user`, `password`, `database`, `sslMode`), or boot fails with an `ArgumentException`. Mark `$password` with `#[SensitiveParameter]`, because PHP does not inherit the attribute.

## API Reference

### PgSqlPublisher

Implements `PublisherInterface`. Sends messages via PostgreSQL `NOTIFY`.

| Method | Description |
|---|---|
| `__construct(PgSqlPubSubConnection $connection, PubSubConfig $config)` | Create a publisher with a PostgreSQL connection and pub/sub configuration |
| `publish(string $channel, Message $message): void` | Publish a message to the given channel --- issues a `NOTIFY` on the prefixed channel |

### PgSqlSubscriber

Implements `SubscriberInterface`. Listens for messages via PostgreSQL `LISTEN`.

| Method | Description |
|---|---|
| `__construct(PgSqlPubSubConnection $connection, PubSubConfig $config)` | Create a subscriber with a PostgreSQL connection and pub/sub configuration |
| `subscribe(string ...$channels): Subscription` | Subscribe to one or more channels --- issues a `LISTEN` for each prefixed channel |
| `psubscribe(string ...$patterns): Subscription` | Always throws `PubSubException` (an `UnsupportedPubSubFeatureException`, which also implements `UnsupportedFeatureExceptionInterface`) --- pattern subscriptions are not supported by PostgreSQL |

### PgSqlSubscription

Implements `Subscription`. Wraps PostgreSQL listener(s) and yields `Message` instances.

| Method | Description |
|---|---|
| `__construct(array $listeners, string $prefix)` | Create a subscription from an array of `PostgresListener` instances and the channel prefix |
| `getIterator(?Duration $idleAfter = null): Generator` | Yields `Message` instances as notifications arrive --- strips the prefix from channel names. With `$idleAfter`, also yields `null` each time that long passes without a notification. Iterate a subscription once: iterating again can lose a message that was read ahead |
| `cancel(): void` | Unlisten from all channels and stop receiving notifications |

### PgSqlPubSubConnection

Manages the async PostgreSQL connection used for pub/sub. Lazily connects on first use.

| Method | Description |
|---|---|
| `__construct(string $host, int $port, ?string $user, ?string $password, ?string $database, string $prefix, ?string $sslMode)` | Create a connection with host (`127.0.0.1`), port (`5432`), optional user/password/database, channel prefix (`marko_`) and optional libpq `sslmode` (`verify-full` recommended). Throws `PubSubException` for an unknown `sslmode` |
| `connection(): PostgresConnection` | Get the async PostgreSQL connection --- lazily connected on first call |
| `disconnect(): void` | Disconnect and release the connection instance |
| `isConnected(): bool` | Check whether a connection instance is currently active |
