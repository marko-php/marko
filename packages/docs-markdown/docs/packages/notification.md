---
title: marko/notification
description: Notification system contracts and channels -- send notifications to users via mail, database, or custom channels from a single API.
---

Notification system contracts and channels --- send notifications to users via mail, database, or custom channels from a single API. This package provides the core notification infrastructure: `NotificationInterface` for defining notifications, `NotifiableInterface` for entities that receive them, `ChannelInterface` for delivery mechanisms, and `NotificationSender` for dispatching. Built-in channels include mail and database. Notifications can also be queued for background delivery when [marko/queue](/docs/packages/queue/) is installed.

## Installation

```bash
composer require marko/notification
```

The `mail` channel needs [`marko/mail`](/docs/packages/mail/) and a mail driver. The `database` channel needs [`marko/notification-database`](/docs/packages/notification-database/), which owns the `notifications` table, and a database driver.

## Usage

### Defining a Notification

Implement `NotificationInterface` to define what channels to use and how to format the notification for each:

```php title="app/shop/src/Notification/OrderShippedNotification.php"
<?php

declare(strict_types=1);

namespace App\Shop\Notification;

use Marko\Mail\Message;
use Marko\Notification\Contracts\NotifiableInterface;
use Marko\Notification\Contracts\NotificationInterface;

class OrderShippedNotification implements NotificationInterface
{
    public function __construct(
        private string $trackingNumber,
    ) {}

    public function channels(
        NotifiableInterface $notifiable,
    ): array {
        return ['mail', 'database'];
    }

    public function toMail(
        NotifiableInterface $notifiable,
    ): Message {
        return Message::create()
            ->from('orders@example.com', 'Store')
            ->subject('Your order has shipped')
            ->html("<p>Tracking: $this->trackingNumber</p>");
    }

    public function toDatabase(
        NotifiableInterface $notifiable,
    ): array {
        return [
            'title' => 'Order Shipped',
            'tracking_number' => $this->trackingNumber,
        ];
    }
}
```

The channels come only from `channels()`. There is no default list in config.

### Making an Entity Notifiable

Implement `NotifiableInterface` on any entity that should receive notifications:

```php title="app/shop/src/Entity/User.php"
<?php

declare(strict_types=1);

namespace App\Shop\Entity;

use Marko\Notification\Contracts\NotifiableInterface;

class User implements NotifiableInterface
{
    public function __construct(
        private int $id,
        private string $email,
    ) {}

    public function routeNotificationFor(
        string $channel,
    ): mixed {
        return match ($channel) {
            'mail' => $this->email,
            default => null,
        };
    }

    public function getNotifiableId(): string|int
    {
        return $this->id;
    }

    public function getNotifiableType(): string
    {
        return self::class;
    }
}
```

### Sending Notifications

Inject `NotificationSenderInterface` and dispatch:

```php title="app/shop/src/Service/OrderService.php"
<?php

declare(strict_types=1);

namespace App\Shop\Service;

use App\Shop\Entity\User;
use App\Shop\Notification\OrderShippedNotification;
use Marko\Notification\Contracts\NotificationSenderInterface;

class OrderService
{
    public function __construct(
        private NotificationSenderInterface $notificationSender,
    ) {}

    public function shipOrder(
        User $user,
        string $trackingNumber,
    ): void {
        $this->notificationSender->send(
            $user,
            new OrderShippedNotification($trackingNumber),
        );
    }
}
```

Type against the interface, not the concrete `NotificationSender`: the module binds `NotificationSenderInterface` to `NotificationSender`, and only code typed against the interface can be swapped for [`FakeNotificationSender`](/docs/packages/testing/) in tests. Code typed against the concrete class still works but always gets the real sender.

### Sending to Multiple Recipients

Pass an array of notifiables:

```php
$this->notificationSender->send(
    [$user1, $user2],
    new OrderShippedNotification($trackingNumber),
);
```

### Queuing Notifications

Queue for background delivery (requires [marko/queue](/docs/packages/queue/)):

```php
$this->notificationSender->queue(
    $user,
    new OrderShippedNotification($trackingNumber),
);
```

`queue()` pushes one `SendNotificationJob` for each channel and recipient. A channel that sends in batches (see [`BatchChannelInterface`](#batchchannelinterface)) gets one job for all its recipients. Each job retries alone, so when the `database` job fails, the queue does not send the `mail` job again.

The channels are decided when the notification is queued, not when the worker runs. `channels()` and any `ChannelResolver` Preference run in `queue()`, so a change made after that does not affect jobs already queued. `queue()` checks every channel name and builds no channel. It throws a `NotificationException` for a channel that is not registered, before it pushes anything. A notification with no channels pushes no job.

`queue()` builds all the jobs first, then pushes them one by one. If the queue itself fails partway, the jobs pushed before the failure stay queued.

Restart your queue workers when you deploy. A worker that still runs older code ignores the channel of a new job and sends on every channel.

The job takes the concrete `NotificationSender` (never whatever is bound to `NotificationSenderInterface`) as a parameter of `handle()`, which the container resolves for each run, so a queued notification is always delivered for real and no services are serialized into the payload. Nothing is stored on the job, so a job that fails for the last time is still recorded in the failed-job store. If no queue implementation is available, calling `queue()` throws a `NotificationException` with a suggestion to install a queue driver.

### Sending a Notification Once

Implement `OnceNotificationInterface` instead of `NotificationInterface` when the same notification must not reach a recipient twice, also when the code that sends it runs twice. `onceKey()` names what makes it the same notification:

```php title="app/shop/src/Notification/OrderShippedNotification.php"
<?php

declare(strict_types=1);

namespace App\Shop\Notification;

use Marko\Mail\Message;
use Marko\Notification\Contracts\NotifiableInterface;
use Marko\Notification\Contracts\OnceNotificationInterface;

class OrderShippedNotification implements OnceNotificationInterface
{
    public function __construct(
        private int $orderId,
        private string $trackingNumber,
    ) {}

    public function onceKey(
        NotifiableInterface $notifiable,
    ): string {
        return "order-shipped:$this->orderId";
    }

    public function channels(
        NotifiableInterface $notifiable,
    ): array {
        return ['mail', 'database'];
    }

    public function toMail(
        NotifiableInterface $notifiable,
    ): Message {
        return Message::create()
            ->from('orders@example.com', 'Store')
            ->subject('Your order has shipped')
            ->html("<p>Tracking: $this->trackingNumber</p>");
    }

    public function toDatabase(
        NotifiableInterface $notifiable,
    ): array {
        return [
            'title' => 'Order Shipped',
            'tracking_number' => $this->trackingNumber,
        ];
    }
}
```

Start the key with a name, as in `order-shipped:42`. The key must give the same value every time it is called for the same notification and recipient. An empty key throws a `NotificationException`.

Before it sends on a channel, `NotificationSender` makes a claim: the key, the recipient (`getNotifiableType()` plus `getNotifiableId()`) and the channel. If the claim already exists, the sender skips that recipient on that channel. The notification class is not part of a claim, so two notification classes that return the same key block each other.

Claims are made in the process that delivers. `queue()` does not claim, so queueing the same notification twice gives two jobs, and the second job finds the claim and sends nothing.

A claim needs a store that remembers it. [`marko/notification-database`](/docs/packages/notification-database/) ships one, or bind your own `NotificationClaimStoreInterface`. When no store is bound, `send()` and `queue()` throw a `NotificationException` that names the interface, before anything is sent or pushed.

When a send fails, the sender releases the claim, so a retry delivers. If the release itself fails, a `NotificationException` names the claim and carries the original error, because that claim would block the retry.

Know these limits:

- The claim is kept for a time the store decides. After that the same notification can be sent again. The database store keeps claims 30 days by default.
- A process that dies during a send keeps its claim. A crash or a job timeout, which ends the worker, leaves no chance to release it. The notification may not have gone out, and it is not sent again until the claim expires. Set the mailer's timeout below the job's.
- A claim made inside a database transaction disappears when the transaction rolls back, although the email is out. Send after the commit.
- A custom batch channel must deliver to all recipients or to none. When `sendMany()` throws, the sender releases all claims of the batch, so a partial delivery is sent again.

### Channel Resolution

`ChannelResolver::resolve()` maps each channel name to the notifiables whose `channels()` declared it. `NotificationSender` uses it to deliver; `FakeNotificationSender` uses it to record the channels a real send would use. Use it yourself when you need the same mapping:

```php
use Marko\Notification\ChannelResolver;

$byChannel = new ChannelResolver()->resolve([$user1, $user2], $notification);
// ['mail' => [$user1], 'database' => [$user1, $user2]]
```

A `#[Preference]` on `ChannelResolver` is the hook for user preferences. This one drops the channels a user switched off. `ChannelPreferences` stands for your own service:

```php title="app/web/src/Notification/PreferenceAwareChannelResolver.php"
<?php

declare(strict_types=1);

namespace App\Web\Notification;

use App\Notification\ChannelPreferences;
use Marko\Core\Attributes\Preference;
use Marko\Notification\ChannelResolver;
use Marko\Notification\Contracts\NotifiableInterface;
use Marko\Notification\Contracts\NotificationInterface;

#[Preference(replaces: ChannelResolver::class)]
class PreferenceAwareChannelResolver extends ChannelResolver
{
    public function __construct(
        private ChannelPreferences $preferences,
    ) {}

    public function resolve(
        array $notifiables,
        NotificationInterface $notification,
    ): array {
        $resolved = [];

        foreach (parent::resolve($notifiables, $notification) as $channel => $recipients) {
            $enabled = array_values(array_filter(
                $recipients,
                fn (NotifiableInterface $notifiable): bool => $this->preferences->isEnabled($notifiable, $channel),
            ));

            if ($enabled !== []) {
                $resolved[$channel] = $enabled;
            }
        }

        return $resolved;
    }
}
```

The Preference applies to `send()`, `queue()` and `FakeNotificationSender`. The fake only gets it when the container builds the fake. `new FakeNotificationSender()` uses the plain resolver.

### Registering Custom Channels

Register channels in your module's `boot` callback in `module.php`. Marko injects typed parameters, so ask for `NotificationManager`:

```php
use App\Sms\SmsChannel;
use App\Sms\SmsClient;
use Marko\Notification\NotificationManager;

return [
    'boot' => function (NotificationManager $notificationManager, SmsClient $smsClient): void {
        $notificationManager->register('sms', new SmsChannel($smsClient));
    },
];
```

`register()` also accepts a closure. The manager calls it again every time the channel is resolved, once per channel per send, and never caches the result. Use a closure when building the channel opens a connection, so booting stays free of connections:

```php
use App\Sms\SmsChannel;
use Marko\Core\Container\ContainerInterface;
use Marko\Notification\NotificationManager;

return [
    'boot' => function (NotificationManager $notificationManager, ContainerInterface $container): void {
        $notificationManager->register('sms', fn (): SmsChannel => $container->get(SmsChannel::class));
    },
];
```

Resolve the client inside the closure, as above. A client injected into `boot` is built while the app boots.

A queued notification must know which channels send in batches without building them. An object that implements `BatchChannelInterface` is known as one. For a closure, pass `batch: true` when it builds a `BatchChannelInterface`. Without it, `queue()` pushes one job per recipient:

```php
$notificationManager->register(
    'sms',
    fn (): SmsChannel => $container->get(SmsChannel::class),
    batch: true,
);
```

`channel()` throws a `NotificationException` when a channel registered with `batch: true` does not implement `BatchChannelInterface`.

## Customization

Bind your own `NotificationSenderInterface` implementation, or replace `NotificationSender` via [Preference](/docs/packages/core/) to add custom behavior like logging or rate limiting. Override `sendOn()`: every delivery goes through it, direct or queued. `send()` runs only for direct sends, because a queued job calls `sendOn()` on the worker.

```php title="app/web/src/Notification/LoggingNotificationSender.php"
<?php

declare(strict_types=1);

namespace App\Web\Notification;

use Marko\Core\Attributes\Preference;
use Marko\Notification\NotificationSender;
use Marko\Notification\Contracts\NotifiableInterface;
use Marko\Notification\Contracts\NotificationInterface;

#[Preference(replaces: NotificationSender::class)]
readonly class LoggingNotificationSender extends NotificationSender
{
    public function sendOn(
        NotifiableInterface|array $notifiables,
        NotificationInterface $notification,
        string $channel,
    ): void {
        // Custom pre-send logic
        parent::sendOn($notifiables, $notification, $channel);
    }
}
```

A plugin works the same way: put it on `NotificationSender::sendOn()` to cover direct and queued sends.

`NotificationSender` takes `?NotificationClaimStoreInterface $notificationClaimStore = null` as its last constructor parameter. A subclass with its own constructor must pass it on to the parent to send once notifications.

## API Reference

### NotificationSenderInterface

Implemented by `NotificationSender` (the real sender) and `Marko\Testing\Fake\FakeNotificationSender`.

```php
<?php

declare(strict_types=1);

namespace Marko\Notification\Contracts;

use Marko\Notification\Contracts\NotifiableInterface;
use Marko\Notification\Contracts\NotificationInterface;

interface NotificationSenderInterface
{
    public function send(
        NotifiableInterface|array $notifiables,
        NotificationInterface $notification,
    ): void;
    public function queue(
        NotifiableInterface|array $notifiables,
        NotificationInterface $notification,
    ): void;
}
```

### ChannelResolver

```php
use Marko\Notification\ChannelResolver;
use Marko\Notification\Contracts\NotificationInterface;

public function resolve(
    array $notifiables,
    NotificationInterface $notification,
): array; // array<string, list<NotifiableInterface>>
```

### NotificationManager

```php
use Closure;
use Marko\Notification\NotificationManager;
use Marko\Notification\Contracts\ChannelInterface;

public function register(
    string $name,
    ChannelInterface|Closure $channel,
    bool $batch = false,
): void;
public function channel(string $name): ChannelInterface;
public function isBatchChannel(string $name): bool;
public function hasChannel(string $name): bool;
public function getRegisteredChannels(): array;
```

### NotificationInterface

```php
<?php

declare(strict_types=1);

namespace Marko\Notification\Contracts;

use Marko\Mail\Message;
use Marko\Notification\Contracts\NotifiableInterface;
interface NotificationInterface
{
    public function channels(NotifiableInterface $notifiable): array;
    public function toMail(NotifiableInterface $notifiable): Message;
    public function toDatabase(NotifiableInterface $notifiable): array;
}
```

### OnceNotificationInterface

Extends `NotificationInterface`. See [Sending a Notification Once](#sending-a-notification-once).

```php
<?php

declare(strict_types=1);

namespace Marko\Notification\Contracts;

use Marko\Notification\Contracts\NotifiableInterface;
use Marko\Notification\Contracts\NotificationInterface;

interface OnceNotificationInterface extends NotificationInterface
{
    public function onceKey(
        NotifiableInterface $notifiable,
    ): string;
}
```

### NotificationClaimStoreInterface

Remembers which once notifications were sent. The store decides how long it keeps a claim.

```php
<?php

declare(strict_types=1);

namespace Marko\Notification\Contracts;

use Marko\Notification\Contracts\NotifiableInterface;

interface NotificationClaimStoreInterface
{
    public function claim(
        string $onceKey,
        NotifiableInterface $notifiable,
        string $channel,
    ): bool;
    public function release(
        string $onceKey,
        NotifiableInterface $notifiable,
        string $channel,
    ): void;
}
```

`claim()` must be atomic: of two processes that claim the same thing at once, one gets `true`. It returns `false` when the claim already exists. When it throws, it must leave no claim behind. `release()` gives a claim up after a failed send, and does nothing when the claim is not there.

### NotificationSender

```php
use Marko\Notification\Contracts\NotificationClaimStoreInterface;
use Marko\Notification\ChannelResolver;
use Marko\Notification\NotificationManager;
use Marko\Queue\QueueInterface;

public function __construct(
    NotificationManager $manager,
    ?QueueInterface $queue = null,
    ChannelResolver $channelResolver = new ChannelResolver(),
    ?NotificationClaimStoreInterface $notificationClaimStore = null,
);
```

### NotifiableInterface

```php
<?php

declare(strict_types=1);

namespace Marko\Notification\Contracts;

interface NotifiableInterface
{
    public function routeNotificationFor(string $channel): mixed;
    public function getNotifiableId(): string|int;
    public function getNotifiableType(): string;
}
```

### ChannelInterface

```php
<?php

declare(strict_types=1);

namespace Marko\Notification\Contracts;

use Marko\Notification\Contracts\NotifiableInterface;
use Marko\Notification\Contracts\NotificationInterface;

interface ChannelInterface
{
    public function send(
        NotifiableInterface $notifiable,
        NotificationInterface $notification,
    ): void;
}
```

### BatchChannelInterface

Channels may opt into batch delivery by implementing `BatchChannelInterface` in addition to `ChannelInterface`. When `NotificationSender` fans out a notification to more than one recipient on the same channel and that channel implements `BatchChannelInterface`, it calls `sendMany()` instead of per-recipient `send()` calls. For non-batch channels the fallback per-recipient path is always used.

A queued batch is one job that retries as a whole. `sendMany()` should deliver to all recipients or to none. A failure that leaves part of the batch delivered would deliver that part again on the retry. For a [once notification](#sending-a-notification-once), the sender releases all claims of the batch when `sendMany()` throws, so a partial delivery is sent again.

```php title="app/sms/src/SmsChannel.php"
<?php

declare(strict_types=1);

namespace App\Sms;

use Marko\Notification\Contracts\BatchChannelInterface;
use Marko\Notification\Contracts\ChannelInterface;
use Marko\Notification\Contracts\NotifiableInterface;
use Marko\Notification\Contracts\NotificationInterface;

class SmsChannel implements ChannelInterface, BatchChannelInterface
{
    public function send(
        NotifiableInterface $notifiable,
        NotificationInterface $notification,
    ): void {
        // single-recipient delivery
    }

    public function sendMany(
        array $notifiables,
        NotificationInterface $notification,
    ): void {
        // bulk delivery in one operation
    }
}
```

The built-in `DatabaseChannel` implements `BatchChannelInterface` and persists multiple recipients via chunked multi-row INSERTs inside one transaction, so a batch is stored whole or not at all. It stamps `created_at` from the injected PSR-20 [`ClockInterface`](/docs/packages/clock/), so a test that passes a [`FakeClock`](/docs/packages/testing/#fakeclock) gets a known timestamp. The time is converted to the [database timezone](/docs/packages/database/#datetimes-and-timezones) (`database.timezone`, UTC by default) before it is written, whatever timezone the clock is in. The `id` of each row comes from core's [`UuidGeneratorInterface`](/docs/packages/core/#generating-uuids).

```php
<?php

declare(strict_types=1);

namespace Marko\Notification\Contracts;

use Marko\Notification\Contracts\NotifiableInterface;
use Marko\Notification\Contracts\NotificationInterface;

interface BatchChannelInterface
{
    /** @param array<NotifiableInterface> $notifiables */
    public function sendMany(
        array $notifiables,
        NotificationInterface $notification,
    ): void;
}
```

### Exceptions

| Exception | Description |
|-----------|-------------|
| `NotificationException` | Base exception for all notification errors --- includes `getContext()` and `getSuggestion()` methods |
| `ChannelException` | Thrown when a channel cannot route or deliver a notification |

`NotificationException` is also thrown when a once notification has no claim store, when its `onceKey()` is empty, and when a claim cannot be released after a failed send.
