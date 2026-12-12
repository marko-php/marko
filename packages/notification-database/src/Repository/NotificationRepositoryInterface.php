<?php

declare(strict_types=1);

namespace Marko\Notification\Database\Repository;

use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Notification\Contracts\NotifiableInterface;
use Marko\Notification\Database\Entity\DatabaseNotification;
use Marko\Notification\Database\Exceptions\InvalidLimitException;
use Marko\Pagination\Contracts\PaginatorInterface;
use Marko\Pagination\Exceptions\PaginationException;

interface NotificationRepositoryInterface
{
    /**
     * Get one page of a notifiable's notifications, newest first.
     *
     * Runs a count as well as the page query, so use latest() for a badge or a dropdown. A page past the last one
     * has no items. $perPage defaults to pagination.per_page and is clamped to pagination.max_per_page. $type is
     * a notification class name, compared exactly with the stored type; null matches every type.
     *
     * @throws PaginationException|ConfigNotFoundException
     */
    public function paginate(
        NotifiableInterface $notifiable,
        int $page = 1,
        ?int $perPage = null,
        ReadState $readState = ReadState::All,
        ?string $type = null,
    ): PaginatorInterface;

    /**
     * Get the newest notifications of a notifiable, at most $limit of them, without a count query.
     *
     * The one for a badge or a dropdown. $limit comes from the developer, so the pagination config does not
     * clamp it. $type is a notification class name, compared exactly with the stored type; null matches every type.
     *
     * @return array<DatabaseNotification>
     * @throws InvalidLimitException
     */
    public function latest(
        NotifiableInterface $notifiable,
        int $limit,
        ReadState $readState = ReadState::All,
        ?string $type = null,
    ): array;

    /**
     * Mark a single notification as read, by ID alone, whoever owns it.
     *
     * For admin and internal use only. Code that takes the ID from a request must use markAsReadFor(),
     * otherwise any user who learns another user's notification ID can mark it as read.
     */
    public function markAsRead(
        string $notificationId,
    ): void;

    /**
     * Mark a single notification as read, only if it belongs to the notifiable.
     *
     * The default for request-driven code. A notification that is already read keeps its original read_at.
     *
     * @return bool True when the notification exists and belongs to the notifiable, false otherwise
     */
    public function markAsReadFor(
        NotifiableInterface $notifiable,
        string $notificationId,
    ): bool;

    /**
     * Mark all notifications as read for a notifiable.
     */
    public function markAllAsRead(
        NotifiableInterface $notifiable,
    ): void;

    /**
     * Delete a single notification by ID alone, whoever owns it.
     *
     * For admin and internal use only. Code that takes the ID from a request must use deleteFor(),
     * otherwise any user who learns another user's notification ID can delete it.
     */
    public function delete(
        string $notificationId,
    ): void;

    /**
     * Delete a single notification, only if it belongs to the notifiable.
     *
     * The default for request-driven code.
     *
     * @return bool True when the notification existed, belonged to the notifiable and was deleted, false otherwise
     */
    public function deleteFor(
        NotifiableInterface $notifiable,
        string $notificationId,
    ): bool;

    /**
     * Delete all notifications for a notifiable.
     */
    public function deleteAll(
        NotifiableInterface $notifiable,
    ): void;

    /**
     * Count unread notifications for a notifiable, of one notification type or, with a null $type, of every type.
     *
     * $type is a notification class name, compared exactly with the stored type.
     */
    public function unreadCount(
        NotifiableInterface $notifiable,
        ?string $type = null,
    ): int;
}
