<?php

declare(strict_types=1);

namespace Marko\Notification\Contracts;

use Marko\Notification\Exceptions\ChannelException;

interface BatchChannelInterface
{
    /**
     * Send the given notification to multiple notifiables in a single batch operation.
     *
     * A queued batch is one job that is retried as a whole, so an implementation should deliver to
     * all notifiables or to none: a failure that leaves part of the batch delivered would be
     * delivered a second time by the retry. For a OnceNotificationInterface all claims of the batch are
     * released when this throws, so a partial delivery is repeated.
     *
     * @param array<NotifiableInterface> $notifiables
     * @throws ChannelException On batch delivery failure
     */
    public function sendMany(
        array $notifiables,
        NotificationInterface $notification,
    ): void;
}
