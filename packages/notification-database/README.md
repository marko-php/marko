# marko/notification-database

Database notification storage — persist, query, and manage notification read state in the database.

## Installation

```bash
composer require marko/notification-database
```

You also need a database driver, such as `marko/database-pgsql` or `marko/database-mysql`. Then run `marko db:migrate` to create the `notifications` table.

## Quick Example

```php
use Marko\Notification\Database\Repository\NotificationRepositoryInterface;

public function __construct(
    private NotificationRepositoryInterface $notificationRepository,
) {}

// Fetch all notifications for a user
$notifications = $this->notificationRepository->forNotifiable($user);

// Count unread
$count = $this->notificationRepository->unreadCount($user);

// Mark all as read
$this->notificationRepository->markAllAsRead($user);
```

## Documentation

Full usage, API reference, and examples: [marko/notification-database](https://marko.build/docs/packages/notification-database/)
