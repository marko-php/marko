<?php

declare(strict_types=1);

namespace Marko\Notification\Database\Repository;

use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Database\Config\DatabaseTimezoneConfig;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Notification\Contracts\NotifiableInterface;
use Marko\Notification\Database\Entity\DatabaseNotification;
use Marko\Notification\Database\Exceptions\InvalidLimitException;
use Marko\Pagination\Config\PaginationConfig;
use Marko\Pagination\Contracts\PaginatorInterface;
use Marko\Pagination\Exceptions\PaginationException;
use Marko\Pagination\OffsetPaginator;
use Psr\Clock\ClockInterface;

/**
 * read_at is written in the database timezone (`database.timezone`, UTC by
 * default), the same zone DatabaseChannel writes created_at in.
 */
class DatabaseNotificationRepository implements NotificationRepositoryInterface
{
    private const string TABLE = 'notifications';

    public function __construct(
        private ConnectionInterface $connection,
        private ClockInterface $clock,
        private DatabaseTimezoneConfig $databaseTimezoneConfig,
        private PaginationConfig $paginationConfig,
    ) {}

    /**
     * The notifications table name quoted for the connection's SQL dialect.
     */
    private function table(): string
    {
        return $this->connection->quoteIdentifier(self::TABLE);
    }

    /**
     * @throws PaginationException|ConfigNotFoundException
     */
    public function paginate(
        NotifiableInterface $notifiable,
        int $page = 1,
        ?int $perPage = null,
        ReadState $readState = ReadState::All,
        ?string $type = null,
    ): PaginatorInterface {
        if ($page < 1) {
            throw PaginationException::invalidPage($page);
        }

        $perPage = $this->paginationConfig->clampPerPage($perPage ?? $this->paginationConfig->perPage());
        $offset = ($page - 1) * $perPage;
        $total = $this->count($notifiable, $readState, $type);

        // On overflow the offset turns into a float. Compare it here and never pass it on as an int.
        if ($offset >= $total) {
            return new OffsetPaginator([], $total, $perPage, $page);
        }

        $items = $this->newestFirst($notifiable, $readState, $type, $perPage, (int) $offset);

        return new OffsetPaginator($items, $total, $perPage, $page);
    }

    /**
     * @throws InvalidLimitException
     */
    public function latest(
        NotifiableInterface $notifiable,
        int $limit,
        ReadState $readState = ReadState::All,
        ?string $type = null,
    ): array {
        if ($limit < 1) {
            throw InvalidLimitException::belowOne($limit);
        }

        return $this->newestFirst($notifiable, $readState, $type, $limit, 0);
    }

    /**
     * LIMIT and OFFSET are written into the SQL as integers, not bound: a bound limit can pass on SQLite and fail
     * on MySQL. The id breaks ties between rows that share a created_at, as a batch send gives them, so a row
     * cannot appear on two pages or on none.
     *
     * @return array<DatabaseNotification>
     */
    private function newestFirst(
        NotifiableInterface $notifiable,
        ReadState $readState,
        ?string $type,
        int $limit,
        int $offset,
    ): array {
        [$where, $bindings] = $this->conditions($notifiable, $readState, $type);
        $rows = $this->connection->query(
            "SELECT * FROM {$this->table()} WHERE $where ORDER BY created_at DESC, id DESC LIMIT $limit OFFSET $offset",
            $bindings,
        );

        return array_map($this->hydrate(...), $rows);
    }

    /**
     * The WHERE conditions and bindings shared by every inbox query, so a page and its total cannot disagree.
     *
     * @return array{string, array<string>}
     */
    private function conditions(
        NotifiableInterface $notifiable,
        ReadState $readState,
        ?string $type,
    ): array {
        $conditions = ['notifiable_type = ?', 'notifiable_id = ?'];
        $bindings = [$notifiable->getNotifiableType(), (string) $notifiable->getNotifiableId()];

        $readCondition = match ($readState) {
            ReadState::All => null,
            ReadState::Unread => 'read_at IS NULL',
            ReadState::Read => 'read_at IS NOT NULL',
        };

        if ($readCondition !== null) {
            $conditions[] = $readCondition;
        }

        if ($type !== null) {
            $conditions[] = 'type = ?';
            $bindings[] = $type;
        }

        return [implode(' AND ', $conditions), $bindings];
    }

    public function markAsRead(
        string $notificationId,
    ): void {
        $this->connection->execute(
            "UPDATE {$this->table()} SET read_at = ? WHERE id = ?",
            [$this->databaseTimezoneConfig->format($this->clock->now()), $notificationId],
        );
    }

    /**
     * Only an unread row is updated, so the original read_at survives. When nothing was updated the row is
     * looked up, because "already read" and "not yours or missing" both report zero affected rows (MySQL
     * also reports zero when the new value equals the old one).
     */
    public function markAsReadFor(
        NotifiableInterface $notifiable,
        string $notificationId,
    ): bool {
        $owner = [$notifiable->getNotifiableType(), (string) $notifiable->getNotifiableId()];

        $updated = $this->connection->execute(
            "UPDATE {$this->table()} SET read_at = ? WHERE id = ? AND notifiable_type = ? AND notifiable_id = ? AND read_at IS NULL",
            [$this->databaseTimezoneConfig->format($this->clock->now()), $notificationId, ...$owner],
        );

        if ($updated > 0) {
            return true;
        }

        $result = $this->connection->query(
            "SELECT COUNT(*) as count FROM {$this->table()} WHERE id = ? AND notifiable_type = ? AND notifiable_id = ?",
            [$notificationId, ...$owner],
        );

        return (int) ($result[0]['count'] ?? 0) > 0;
    }

    public function markAllAsRead(
        NotifiableInterface $notifiable,
    ): void {
        $this->connection->execute(
            "UPDATE {$this->table()} SET read_at = ? WHERE notifiable_type = ? AND notifiable_id = ? AND read_at IS NULL",
            [
                $this->databaseTimezoneConfig->format($this->clock->now()),
                $notifiable->getNotifiableType(),
                (string) $notifiable->getNotifiableId(),
            ],
        );
    }

    public function delete(
        string $notificationId,
    ): void {
        $this->connection->execute(
            "DELETE FROM {$this->table()} WHERE id = ?",
            [$notificationId],
        );
    }

    public function deleteFor(
        NotifiableInterface $notifiable,
        string $notificationId,
    ): bool {
        $deleted = $this->connection->execute(
            "DELETE FROM {$this->table()} WHERE id = ? AND notifiable_type = ? AND notifiable_id = ?",
            [$notificationId, $notifiable->getNotifiableType(), (string) $notifiable->getNotifiableId()],
        );

        return $deleted > 0;
    }

    public function deleteAll(
        NotifiableInterface $notifiable,
    ): void {
        $this->connection->execute(
            "DELETE FROM {$this->table()} WHERE notifiable_type = ? AND notifiable_id = ?",
            [$notifiable->getNotifiableType(), (string) $notifiable->getNotifiableId()],
        );
    }

    public function unreadCount(
        NotifiableInterface $notifiable,
        ?string $type = null,
    ): int {
        return $this->count($notifiable, ReadState::Unread, $type);
    }

    private function count(
        NotifiableInterface $notifiable,
        ReadState $readState,
        ?string $type,
    ): int {
        [$where, $bindings] = $this->conditions($notifiable, $readState, $type);
        $result = $this->connection->query(
            "SELECT COUNT(*) as count FROM {$this->table()} WHERE $where",
            $bindings,
        );

        return (int) ($result[0]['count'] ?? 0);
    }

    private function hydrate(
        array $row,
    ): DatabaseNotification {
        $notification = new DatabaseNotification();
        $notification->id = $row['id'];
        $notification->type = $row['type'];
        $notification->notifiableType = $row['notifiable_type'];
        $notification->notifiableId = $row['notifiable_id'];
        $notification->data = $row['data'];
        $notification->readAt = $row['read_at'] ?? null;
        $notification->createdAt = $row['created_at'];

        return $notification;
    }
}
