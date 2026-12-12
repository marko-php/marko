<?php

declare(strict_types=1);

namespace Marko\Notification\Contracts;

interface OnceNotificationInterface extends NotificationInterface
{
    /**
     * Name what makes this notification the same notification for a recipient.
     *
     * Two notifications with the same key are the same notification for this recipient, whatever their
     * class. Start the key with a name, for example `order-shipped:42`. It must give the same value
     * every time it is called for the same notification and recipient.
     */
    public function onceKey(
        NotifiableInterface $notifiable,
    ): string;
}
