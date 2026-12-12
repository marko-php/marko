<?php

declare(strict_types=1);

namespace Marko\Notification\Contracts;

use Throwable;

interface NotificationClaimStoreInterface
{
    /**
     * Claim a once notification for a recipient on a channel.
     *
     * Must be atomic: of two processes that claim the same thing at once, one gets true. A recipient is
     * getNotifiableType() plus getNotifiableId() as a string. The store decides how long a claim is kept.
     * When it throws, it must leave no claim behind.
     *
     * @return bool True when this call made the claim, false when it was already there
     * @throws Throwable When the store fails
     */
    public function claim(
        string $onceKey,
        NotifiableInterface $notifiable,
        string $channel,
    ): bool;

    /**
     * Give a claim up after a failed send. Releasing a claim that is not there does nothing.
     *
     * @throws Throwable When the store fails
     */
    public function release(
        string $onceKey,
        NotifiableInterface $notifiable,
        string $channel,
    ): void;
}
