---
title: Notifications
description: Send notifications to users via mail, database, or custom channels --- and manage stored notifications.
---

Marko's notification system lets you send messages to users through multiple channels --- mail, database, or custom --- from a single, unified API. Define a notification once and deliver it to whichever channels each recipient needs. This guide covers setup, sending, database storage, custom channels, and testing.

## Setup

Install the core notification package:

```bash
composer require marko/notification
```

The `mail` channel needs the [mail package](/docs/guides/mail/) with a driver:

```bash
composer require marko/mail marko/mail-smtp
```

To persist notifications in the database, also install the database storage package. It needs a [database driver and connection](/docs/guides/database/#setup). Run `marko db:migrate` afterwards to create the `notifications` table:

```bash
composer require marko/notification-database
marko db:migrate
```

For background delivery, install a queue driver such as [marko/queue-database](/docs/packages/queue-database/) or [marko/queue-sync](/docs/packages/queue-sync/).

## Creating Notifications

A notification implements `NotificationInterface`, declaring which channels it supports and how to format the message for each:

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

The `channels()` method receives the notifiable, so you can vary channels per recipient --- for example, only sending mail to users who have opted in.

## Making Entities Notifiable

Any entity that receives notifications implements `NotifiableInterface`:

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

The `routeNotificationFor()` method returns routing information for each channel --- an email address for the mail channel, or `null` for channels that don't need explicit routing (like database).

## Sending Notifications

Inject `NotificationSenderInterface` and call `send()`:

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

### Multiple Recipients

Pass an array of notifiables to send the same notification to several users at once:

```php
$this->notificationSender->send(
    [$user1, $user2],
    new OrderShippedNotification($trackingNumber),
);
```

### Queued Delivery

Queue notifications for background processing instead of sending inline. This requires a [queue driver](/docs/packages/queue/):

```php
$this->notificationSender->queue(
    $user,
    new OrderShippedNotification($trackingNumber),
);
```

A queued notification becomes one job per channel and recipient (one job for a channel that sends in batches), so a failed channel retries alone and the others are not sent again. Restart your queue workers when you deploy.

If no queue implementation is available, `queue()` throws a `NotificationException` with a suggestion to install a queue driver.

### Sending Once

When the code that sends a notification can run twice, for example a retried job, implement `OnceNotificationInterface` and return a key that starts with a name, such as `order-shipped:42`, from `onceKey()`. Marko then delivers the notification once per recipient and channel. It needs a claim store: `marko/notification-database` ships one, and `marko db:migrate` creates its table. See [Sending a Notification Once](/docs/packages/notification/#sending-a-notification-once) for the example and the limits.

## Database Notifications

When the `database` channel is used, notifications are persisted to a `notifications` table. The `marko/notification-database` package provides a repository for querying and managing them.

### Querying Notifications

Inject `NotificationRepositoryInterface` to fetch notifications for a user. `paginate()` returns one page of an inbox with its total, and `latest()` returns the newest few for a dropdown. See [marko/notification-database](/docs/packages/notification-database/) for read state and type filters.

```php title="app/shop/src/Controller/NotificationController.php"
<?php

declare(strict_types=1);

namespace App\Shop\Controller;

use App\Entity\User;
use Marko\Authentication\Attributes\CurrentUser;
use Marko\Authentication\Middleware\AuthMiddleware;
use Marko\Notification\Database\Repository\NotificationRepositoryInterface;
use Marko\Routing\Attributes\FromQuery;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Middleware;

#[Middleware(AuthMiddleware::class)]
class NotificationController
{
    public function __construct(
        private NotificationRepositoryInterface $notificationRepository,
    ) {}

    #[Get('/notifications')]
    public function index(
        #[CurrentUser] User $user,
        #[FromQuery] int $page = 1,
    ): array {
        return $this->notificationRepository->paginate($user, max(1, $page))->toArray();
    }

    #[Get('/notifications/latest')]
    public function dropdown(
        #[CurrentUser] User $user,
    ): array {
        return $this->notificationRepository->latest($user, 5);
    }

    #[Get('/notifications/unread-count')]
    public function unreadCount(
        #[CurrentUser] User $user,
    ): array {
        return ['unread' => $this->notificationRepository->unreadCount($user)];
    }
}
```

[`#[CurrentUser]`](/docs/packages/authentication/#the-current-user-in-controllers) from `marko/authentication` passes the signed-in user. Without the attribute, the router takes a new, empty `User` from the container. `User` must be the class your guard signs in, and it implements `NotifiableInterface`.

### Reading Notification Data

Each `DatabaseNotification` stores its payload as JSON. Decode it to access the original data from `toDatabase()`:

```php
use Marko\Notification\Database\Repository\NotificationRepositoryInterface;
use Marko\Notification\Database\Repository\ReadState;

$unread = $this->notificationRepository->latest($user, 10, ReadState::Unread);

foreach ($unread as $notification) {
    $data = json_decode($notification->data, true);
    // $data['title'], $data['tracking_number'], etc.
}
```

### Marking as Read

Mark individual notifications or all at once:

```php
// Mark one of the user's notifications as read (false: not found or not theirs)
$this->notificationRepository->markAsReadFor($user, $notificationId);

// Mark all notifications as read for a user
$this->notificationRepository->markAllAsRead($user);
```

### Deleting Notifications

```php
// Delete one of the user's notifications (false: not found or not theirs)
$this->notificationRepository->deleteFor($user, $notificationId);

// Delete all notifications for a user
$this->notificationRepository->deleteAll($user);
```

When the notification ID comes from a request, always use the owner-scoped `markAsReadFor()` and `deleteFor()`. The unscoped `markAsRead($id)` and `delete($id)` act on any notification by ID and are meant for admin and internal code. See the [notification-database docs](/docs/packages/notification-database/) for details.

## Custom Channels

Create a custom channel by implementing `ChannelInterface`, then register it with `NotificationManager`:

```php title="app/sms/src/SmsChannel.php"
<?php

declare(strict_types=1);

namespace App\Sms;

use Marko\Notification\Contracts\ChannelInterface;
use Marko\Notification\Contracts\NotifiableInterface;
use Marko\Notification\Contracts\NotificationInterface;
use Marko\Notification\Exceptions\ChannelException;

class SmsChannel implements ChannelInterface
{
    public function __construct(
        private SmsClient $smsClient,
    ) {}

    public function send(
        NotifiableInterface $notifiable,
        NotificationInterface $notification,
    ): void {
        $phone = $notifiable->routeNotificationFor('sms');

        if (
            $phone === null
            || $phone === ''
        ) {
            throw ChannelException::routeMissing(channel: 'sms', notifiableType: $notifiable->getNotifiableType());
        }

        // Send via your SMS provider
        $this->smsClient->send($phone, $notification->toSms($notifiable));
    }
}
```

Register the channel in your module's `boot` callback in `module.php`. Marko injects typed parameters, so ask for `NotificationManager`:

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

Then reference `'sms'` in any notification's `channels()` method.

## Testing

To check which notifications your code sends without delivering them, bind `FakeNotificationSender` from [marko/testing](/docs/packages/testing/) to `NotificationSenderInterface`. It records the channels a real send would use, keeps sent and queued apart, and matches notifiables by type and id:

```php
use Marko\Notification\Contracts\NotificationSenderInterface;
use Marko\Testing\Fake\FakeNotificationSender;

test('it notifies the customer when an order ships', function (): void {
    $notifications = new FakeNotificationSender();
    $container->instance(NotificationSenderInterface::class, $notifications);

    $container->get(OrderService::class)->shipOrder($user, 'TRACK-123');

    $notifications->assertSentTo(
        $user,
        OrderShippedNotification::class,
        fn (OrderShippedNotification $n, array $channels) => in_array('mail', $channels, true),
    );
});
```

To test the delivery itself, mock `ChannelInterface` and wire a real `NotificationManager`:

```php
use Marko\Notification\Contracts\ChannelInterface;
use Marko\Notification\Contracts\NotifiableInterface;
use Marko\Notification\Contracts\NotificationInterface;
use Marko\Notification\NotificationManager;
use Marko\Notification\NotificationSender;

test('it sends order shipped notification via mail', function (): void {
    $notifiable = $this->createMock(NotifiableInterface::class);

    $mailChannel = $this->createMock(ChannelInterface::class);
    $mailChannel->expects($this->once())
        ->method('send')
        ->with($notifiable, $this->isInstanceOf(NotificationInterface::class));

    $manager = new NotificationManager();
    $manager->register('mail', $mailChannel);

    $sender = new NotificationSender($manager);
    $sender->send($notifiable, new OrderShippedNotification('TRACK-123'));
});
```

To test queued notifications, pass a [`FakeQueue`](/docs/packages/testing/#fakequeue) and check which jobs were pushed:

```php
use Marko\Notification\Contracts\ChannelInterface;
use Marko\Notification\Job\SendNotificationJob;
use Marko\Notification\NotificationManager;
use Marko\Notification\NotificationSender;
use Marko\Testing\Fake\FakeQueue;

test('it queues notification for background delivery', function (): void {
    $queue = new FakeQueue();

    $manager = new NotificationManager();
    $manager->register('mail', $this->createStub(ChannelInterface::class));
    $manager->register('database', $this->createStub(ChannelInterface::class));
    $sender = new NotificationSender($manager, $queue);

    $sender->queue(new User(1, 'ada@example.com'), new OrderShippedNotification('TRACK-456'));

    $queue->assertPushed(SendNotificationJob::class);
    expect($queue->pushed)->toHaveCount(2);
});
```

`OrderShippedNotification` uses two channels, so the sender pushes two jobs. Queueing throws a `NotificationException` for a channel that is not registered, which is why the test registers both.

## Related Links

- [marko/notification](/docs/packages/notification/) --- full API reference for the core notification package
- [marko/notification-database](/docs/packages/notification-database/) --- database storage API and entity reference
- [Mail guide](/docs/guides/mail/) --- sending standalone emails
- [Queues guide](/docs/guides/queues/) --- background job processing
