<?php

declare(strict_types=1);

namespace Marko\Notification\Contracts;

use Marko\Notification\Exceptions\ChannelException;
use Marko\Notification\Exceptions\NotificationException;
use Throwable;

interface NotificationSenderInterface
{
    /**
     * Send a notification to the given notifiable(s) on every channel the notification declares.
     *
     * Throws NotificationException for a OnceNotificationInterface when no NotificationClaimStoreInterface is bound.
     * What the claim store throws reaches the caller unchanged.
     *
     * @param NotifiableInterface|array<NotifiableInterface> $notifiables
     * @throws NotificationException|ChannelException|Throwable
     */
    public function send(
        NotifiableInterface|array $notifiables,
        NotificationInterface $notification,
    ): void;

    /**
     * Queue a notification for later sending, as one job per channel and recipient (one job per
     * recipients list for a channel that sends in batches), so a failed job retries alone.
     *
     * The channels are decided now, not when the worker runs. Throws for a OnceNotificationInterface when no
     * NotificationClaimStoreInterface is bound, before anything is pushed.
     *
     * @param NotifiableInterface|array<NotifiableInterface> $notifiables
     * @throws NotificationException When no queue is available, or a channel is not registered
     */
    public function queue(
        NotifiableInterface|array $notifiables,
        NotificationInterface $notification,
    ): void;
}
