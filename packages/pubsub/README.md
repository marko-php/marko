# marko/pubsub

Real-time publish/subscribe messaging contracts — type-hint against a stable interface and swap drivers without changing application code.

## Overview

`marko/pubsub` provides the core contracts for publish/subscribe messaging in Marko. It defines `PublisherInterface`, `SubscriberInterface`, `Subscription`, and the `Message` value object. The package ships no driver of its own — install a driver package such as `marko/pubsub-pgsql` or `marko/pubsub-redis` to get a concrete implementation.

## Installation

```bash
composer require marko/pubsub
```

## Usage

Type-hint against the interfaces in your services and let the container inject the active driver.

```php
use Marko\PubSub\Message;
use Marko\PubSub\PublisherInterface;
use Marko\PubSub\SubscriberInterface;

// Publishing
$publisher->publish(
    channel: 'orders',
    message: new Message(
        'orders',
        json_encode(['id' => $order->id, 'status' => 'placed']),
    ),
);

// Subscribing
$subscription = $subscriber->subscribe('orders');

foreach ($subscription as $message) {
    $data = json_decode($message->payload, true);
}

// Cancel when done
$subscription->cancel();

// Pattern subscriptions (Redis driver only)
$subscription = $subscriber->psubscribe('orders.*');
```

The driver package you install is the one that runs; there is no setting to choose it. Every driver applies the channel prefix:

```php title="config/pubsub.php"
<?php

declare(strict_types=1);

// config/pubsub.php
return [
    'prefix' => 'marko:',  // channel prefix (PUBSUB_PREFIX)
];
```

## API Reference

### `PublisherInterface`

```php
<?php

declare(strict_types=1);

namespace Marko\PubSub;

interface PublisherInterface
{
    public function publish(
        string $channel,
        Message $message,
    ): void;
}
```

### `SubscriberInterface`

```php
<?php

declare(strict_types=1);

namespace Marko\PubSub;

interface SubscriberInterface
{
    public function subscribe(string ...$channels): Subscription;
    public function psubscribe(string ...$patterns): Subscription;
}
```

### `Message`

```php
<?php

declare(strict_types=1);

namespace Marko\PubSub;

readonly class Message
{
    public function __construct(
        public string $channel,
        public string $payload,
        public ?string $pattern = null,
    ) {}
}
```

### `Subscription`

```php
<?php

declare(strict_types=1);

namespace Marko\PubSub;

use Generator;
use IteratorAggregate;
use Time\Duration;

interface Subscription extends IteratorAggregate
{
    /**
     * With $idleAfter, also yields null each time that long passes without a message.
     * Iterate a subscription once: iterating again can lose a message read ahead.
     *
     * @return ($idleAfter is null ? Generator<int, Message> : Generator<int, Message|null>)
     */
    public function getIterator(?Duration $idleAfter = null): Generator;
    public function cancel(): void;
}
```

### `PubSubException`

Named constructors for all failure scenarios:

| Factory method | When thrown |
|---|---|
| `connectionFailed(string $driver, string $reason)` | Driver cannot connect |
| `subscriptionFailed(string $channel, string $reason)` | Subscribe call fails |
| `publishFailed(string $channel, string $reason)` | Publish call fails |
| `patternSubscriptionNotSupported(string $driver)` | `psubscribe()` on a driver that does not support patterns. Returns an `UnsupportedPubSubFeatureException`, which extends `PubSubException` and implements `UnsupportedFeatureExceptionInterface` |

## Documentation

Full usage, API reference, and examples: [marko/pubsub](https://marko.build/docs/packages/pubsub/)
