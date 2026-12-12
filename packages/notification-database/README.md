# marko/notification-database

Database notification storage — persist, query, and manage notification read state in the database.

## Installation

```bash
composer require marko/notification-database
```

You also need a database driver, such as `marko/database-pgsql` or `marko/database-mysql`. Then run `marko db:migrate` to create the `notifications` and `notification_claims` tables.

## Quick Example

```php
use Marko\Notification\Database\Repository\NotificationRepositoryInterface;
use Marko\Notification\Database\Repository\ReadState;

public function __construct(
    private NotificationRepositoryInterface $notificationRepository,
) {}

// Fetch one page of a user's unread notifications
$page = $this->notificationRepository->paginate($user, readState: ReadState::Unread);

// Count unread
$count = $this->notificationRepository->unreadCount($user);

// Mark all as read
$this->notificationRepository->markAllAsRead($user);
```

## Documentation

Full usage, API reference, and examples: [marko/notification-database](https://marko.build/docs/packages/notification-database/)
