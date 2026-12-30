---
title: marko/notification-database
description: Database notification storage — persist, query, and manage notification read state in the database.
---

Database notification storage --- persist, query, and manage notification read state in the database. Provides the `DatabaseNotification` entity, `NotificationRepositoryInterface`, and a `DatabaseNotificationRepository` implementation. Query a user's notifications, mark them as read, count unread notifications, and clean up old ones. It also ships `DatabaseNotificationClaimStore`, which remembers what was sent so a [once notification](/docs/packages/notification/#sending-a-notification-once) is delivered once.

Works with the database channel from [`marko/notification`](/docs/packages/notification/) and requires [`marko/database`](/docs/packages/database/) for the database connection.

## Installation

```bash
composer require marko/notification-database
```

Install a database driver too, such as [`marko/database-pgsql`](/docs/packages/database-pgsql/) or [`marko/database-mysql`](/docs/packages/database-mysql/). Then create the `notifications` and `notification_claims` tables from the entities the package ships:

```bash
marko db:migrate
```

## Usage

### Querying Notifications

Inject the repository to fetch notifications for a notifiable entity. Use `paginate()` for an inbox page and `latest()` for a badge or a dropdown:

```php title="app/shop/src/Controller/NotificationController.php"
<?php

declare(strict_types=1);

namespace App\Shop\Controller;

use App\Entity\User;
use App\Notifications\OrderShippedNotification;
use Marko\Authentication\Attributes\CurrentUser;
use Marko\Authentication\Middleware\AuthMiddleware;
use Marko\Notification\Database\Repository\NotificationRepositoryInterface;
use Marko\Notification\Database\Repository\ReadState;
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
        return $this->notificationRepository->paginate(
            $user,
            max(1, $page),
            readState: ReadState::Unread,
        )->toArray();
    }

    #[Get('/notifications/latest')]
    public function dropdown(
        #[CurrentUser] User $user,
    ): array {
        return $this->notificationRepository->latest($user, 5);
    }

    #[Get('/notifications/shipped-count')]
    public function shippedBadge(
        #[CurrentUser] User $user,
    ): array {
        return ['unread' => $this->notificationRepository->unreadCount($user, OrderShippedNotification::class)];
    }
}
```

[`#[CurrentUser]`](/docs/packages/authentication/#the-current-user-in-controllers) from `marko/authentication` passes the signed-in user. Without the attribute, the router takes a new, empty `User` from the container. `User` must be the class your guard signs in, and it implements `NotifiableInterface`.

`paginate()` returns a [`PaginatorInterface`](/docs/packages/pagination/) with the items, the total and the last page. A controller returns `toArray()` to send it as JSON. `paginate()` runs a count query as well as the page query. Rows are ordered newest first.

- `$page` must be 1 or more. A lower page throws a `PaginationException`, so clamp a page that comes from a request, as the example does. A page past the last one is not an error: it returns an empty `items()`.
- `$perPage` defaults to `pagination.per_page` and is clamped to `pagination.max_per_page`. See the [pagination page](/docs/packages/pagination/) for both settings.

`latest()` returns an array of `DatabaseNotification` and runs no count query. Its `$limit` must be 1 or more, or it throws an `InvalidLimitException`. The pagination config does not clamp it, because it comes from your code and not from a request.

Both methods take a `ReadState` (`All`, `Unread` or `Read`) and an optional `$type`. `$type` is a notification class name, compared exactly with the stored type, so a subclass does not match its parent. `unreadCount()` takes the same optional `$type`.

### Marking as Read

Mark individual notifications or all at once:

```php
// Mark one of the user's notifications as read
if (!$this->notificationRepository->markAsReadFor($user, $notificationId)) {
    // Not found, or it belongs to someone else: respond 404
}

// Mark all notifications as read for a user
$this->notificationRepository->markAllAsRead($user);
```

`markAsReadFor()` only touches a notification whose `notifiable_type` and `notifiable_id` match the given notifiable, and returns `false` when there is no such notification. Use it whenever the ID comes from a request (`POST /notifications/{id}/read`): otherwise anyone who learns another user's notification ID could mark it as read. A notification that is already read keeps its original `read_at` and still returns `true`.

`markAsRead(string $notificationId)` marks a notification by ID alone, whoever owns it. Keep it for admin and internal code that has already decided the caller may act on that notification.

`read_at` is read from the injected PSR-20 [`ClockInterface`](/docs/packages/clock/) and written in the [database timezone](/docs/packages/database/#datetimes-and-timezones) (`database.timezone`, UTC by default), the same zone `DatabaseChannel` writes `created_at` in. In tests, construct `DatabaseNotificationRepository` with a connection, a [`FakeClock`](/docs/packages/testing/#fakeclock), `DatabaseTimezoneConfig::fromName('UTC')` and a `PaginationConfig` to get a known timestamp.

### Fetching Unread Notifications

```php
use Marko\Notification\Database\Repository\ReadState;

$unread = $this->notificationRepository->latest($user, 10, ReadState::Unread);

foreach ($unread as $notification) {
    $data = json_decode($notification->data, true);
    // Process notification data
}
```

### Deleting Notifications

```php
// Delete one of the user's notifications
if (!$this->notificationRepository->deleteFor($user, $notificationId)) {
    // Not found, or it belongs to someone else: respond 404
}

// Delete all notifications for a user
$this->notificationRepository->deleteAll($user);
```

As with marking as read, `deleteFor()` is the default for request-driven code: it deletes only a notification the notifiable owns and returns `false` otherwise. `delete(string $notificationId)` deletes by ID alone and is for admin and internal use.

### Sending a Notification Once

The package binds `NotificationClaimStoreInterface` to `DatabaseNotificationClaimStore`, so a notification that implements `OnceNotificationInterface` works as soon as this package is installed and migrated. See [Sending a Notification Once](/docs/packages/notification/#sending-a-notification-once) for how to write one.

The store keeps one row per claim in the `notification_claims` table. `claim()` inserts the row and skips a duplicate, so of two processes that claim the same thing at once, only one wins. It does not rely on a caught duplicate-key error, which would abort an open transaction on PostgreSQL. `release()` deletes the row.

`config/notification-database.php` sets how long claims are kept:

```php title="config/notification-database.php"
<?php

declare(strict_types=1);

return [
    'claim_retention_days' => 30,
];
```

| Value | Meaning |
|---|---|
| `30` (default) | Claims are kept 30 days. |
| Any positive integer | Claims are kept that many days. |
| `null` | Claims are kept forever. |

Any other value stops the boot with a `ConfigException`. After the retention period the claim is deleted and the same notification can be sent again.

No scheduled command is needed to clean up. Each new claim first deletes a small batch of expired ones, oldest first.

A claim made inside a database transaction is part of that transaction. It disappears when the transaction rolls back, although the email is out, and it holds its rows until the transaction ends. Send after the commit.

## Customization

Replace the repository via Preference to add custom query logic:

```php title="app/web/src/Notification/CustomNotificationRepository.php"
<?php

declare(strict_types=1);

namespace App\Web\Notification;

use Marko\Core\Attributes\Preference;
use Marko\Notification\Contracts\NotifiableInterface;
use Marko\Notification\Database\Repository\DatabaseNotificationRepository;

#[Preference(replaces: DatabaseNotificationRepository::class)]
class CustomNotificationRepository extends DatabaseNotificationRepository
{
    public function unreadCount(
        NotifiableInterface $notifiable,
        ?string $type = null,
    ): int {
        // Custom counting logic (e.g., a cached count)
        return parent::unreadCount($notifiable, $type);
    }
}
```

A class that implements `NotificationRepositoryInterface` itself must implement `paginate()`, `latest()` and `unreadCount()` with the signatures below. A subclass with its own constructor must pass the `PaginationConfig` on to the parent, which takes it as its fourth argument.

Coming from 0.16? See [Mail and Notifications](/docs/guides/upgrading/0-17/#mail-and-notifications) in the upgrade guide for the removed methods, and [Before You Deploy](/docs/guides/upgrading/0-17/#before-you-deploy) for the migration.

## API Reference

### NotificationRepositoryInterface

| Method | Description |
|---|---|
| `paginate(NotifiableInterface $notifiable, int $page = 1, ?int $perPage = null, ReadState $readState = ReadState::All, ?string $type = null): PaginatorInterface` | Get one page of notifications, newest first, with the total. `$perPage` defaults to `pagination.per_page` and is clamped to `pagination.max_per_page`. A `$page` below 1 throws a `PaginationException`. A page past the last one is empty. |
| `latest(NotifiableInterface $notifiable, int $limit, ReadState $readState = ReadState::All, ?string $type = null): array` | Get at most `$limit` notifications, newest first, with no count query. A `$limit` below 1 throws an `InvalidLimitException`. Returns `array<DatabaseNotification>`. |
| `markAsReadFor(NotifiableInterface $notifiable, string $notificationId): bool` | Mark a single notification as read only if it belongs to the notifiable. Returns `false` when it does not exist or belongs to someone else. The default for request-driven code. |
| `markAsRead(string $notificationId): void` | Mark a single notification as read by ID alone, whoever owns it. Admin and internal use only. |
| `markAllAsRead(NotifiableInterface $notifiable): void` | Mark all notifications as read for a notifiable. |
| `deleteFor(NotifiableInterface $notifiable, string $notificationId): bool` | Delete a single notification only if it belongs to the notifiable. Returns `false` when nothing was deleted. The default for request-driven code. |
| `delete(string $notificationId): void` | Delete a single notification by ID alone, whoever owns it. Admin and internal use only. |
| `deleteAll(NotifiableInterface $notifiable): void` | Delete all notifications for a notifiable. |
| `unreadCount(NotifiableInterface $notifiable, ?string $type = null): int` | Count unread notifications for a notifiable. `$type` is the exact notification class name. With `null` it counts every type. |

`$type` in `paginate()`, `latest()` and `unreadCount()` is the exact class name stored in the `type` column. `null` matches every type.

### DatabaseNotificationClaimStore

Implements `Marko\Notification\Contracts\NotificationClaimStoreInterface`. Claim times are written in the [database timezone](/docs/packages/database/#datetimes-and-timezones).

| Method | Description |
|---|---|
| `claim(string $onceKey, NotifiableInterface $notifiable, string $channel): bool` | Claim a once notification for a recipient on a channel. Returns `true` when this call made the claim, `false` when it already existed. |
| `release(string $onceKey, NotifiableInterface $notifiable, string $channel): void` | Delete a claim. Does nothing when it is not there. |

### NotificationClaim

Entity mapped to the `notification_claims` table. The store uses its own SQL and never hydrates the entity. It exists so `marko db:migrate` creates the table.

| Property | Type | Description |
|---|---|---|
| `$id` | `string` | Primary key (varchar 64): the SHA-256 hash of the key, the notifiable type, the notifiable id and the channel. |
| `$onceKey` | `string` | The key from `onceKey()` (text). |
| `$notifiableType` | `string` | Notifiable entity class name. |
| `$notifiableId` | `string` | Notifiable entity ID. |
| `$channel` | `string` | Channel name. |
| `$claimedAt` | `string` | Timestamp of the claim (database timezone). The column has an index. |

The primary key is a hash, so MySQL's index size limit does not apply and its case-insensitive collation does not treat `A-1` and `a-1` as one key. The other columns are there so a person can find and delete a claim.

### NotificationDatabaseConfig

A [typed config object](/docs/packages/config/#typed-config-objects) for `config/notification-database.php`, marked `#[ConfigSection('notification-database')]`. It is a `readonly` class with one public property:

| Property | Description |
|---|---|
| `?int $claimRetentionDays` | Days a claim is kept, from `notification-database.claim_retention_days`. `null` keeps claims forever. A value below 1 stops the boot. |

### ReadState

Enum in `Marko\Notification\Database\Repository`.

| Case | Matches |
|---|---|
| `ReadState::All` | Read and unread notifications. |
| `ReadState::Unread` | Notifications with no `read_at`. |
| `ReadState::Read` | Notifications with a `read_at`. |

### DatabaseNotification

Entity mapped to the `notifications` table.

| Property | Type | Description |
|---|---|---|
| `$id` | `string` | UUID primary key (varchar 36). |
| `$type` | `string` | Notification class name. |
| `$notifiableType` | `string` | Notifiable entity class name. |
| `$notifiableId` | `string` | Notifiable entity ID. |
| `$data` | `string` | JSON-encoded notification data. |
| `$readAt` | `?string` | Timestamp when read (database timezone), or `null` if unread. |
| `$createdAt` | `string` | Timestamp when the notification was created (database timezone). |
