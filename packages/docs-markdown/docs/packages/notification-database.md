---
title: marko/notification-database
description: Database notification storage — persist, query, and manage notification read state in the database.
---

Database notification storage --- persist, query, and manage notification read state in the database. Provides the `DatabaseNotification` entity, `NotificationRepositoryInterface`, and a `DatabaseNotificationRepository` implementation. Query a user's notifications, mark them as read, count unread notifications, and clean up old ones.

Works with the database channel from [`marko/notification`](/docs/packages/notification/) and requires [`marko/database`](/docs/packages/database/) for the database connection.

## Installation

```bash
composer require marko/notification-database
```

Install a database driver too, such as [`marko/database-pgsql`](/docs/packages/database-pgsql/) or [`marko/database-mysql`](/docs/packages/database-mysql/). Then create the `notifications` table from the entity the package ships:

```bash
marko db:migrate
```

## Usage

### Querying Notifications

Inject the repository to fetch notifications for a notifiable entity. Use `paginate()` for an inbox page and `latest()` for a badge or a dropdown:

```php
use App\Notifications\OrderShippedNotification;
use Marko\Notification\Database\Repository\NotificationRepositoryInterface;
use Marko\Notification\Database\Repository\ReadState;
use Marko\Routing\Http\Request;

class NotificationController
{
    public function __construct(
        private NotificationRepositoryInterface $notificationRepository,
    ) {}

    public function index(
        Request $request,
        User $user,
    ): array {
        $page = max(1, (int) $request->query('page', 1));

        return $this->notificationRepository->paginate(
            notifiable: $user,
            page: $page,
            readState: ReadState::Unread,
        )->toArray();
    }

    public function dropdown(
        User $user,
    ): array {
        return $this->notificationRepository->latest($user, 5);
    }

    public function shippedBadge(
        User $user,
    ): int {
        return $this->notificationRepository->unreadCount($user, OrderShippedNotification::class);
    }
}
```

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

## Customization

Replace the repository via Preference to add custom query logic:

```php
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

## Upgrading

`forNotifiable()` and `unread()` are removed, because they loaded every row. Use `paginate()` for an inbox or `latest()` for a badge or dropdown. `unread($user)` becomes `latest($user, 10, ReadState::Unread)` or `paginate($user, readState: ReadState::Unread)`.

The package now requires `marko/pagination`, and the `notifications` table has an index on `(notifiable_type, notifiable_id, created_at)`. Run `marko db:migrate` after upgrading to add it.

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
