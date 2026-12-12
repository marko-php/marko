<?php

declare(strict_types=1);

namespace Marko\Notification\Job;

use AllowDynamicProperties;
use Marko\Notification\Contracts\NotifiableInterface;
use Marko\Notification\Contracts\NotificationInterface;
use Marko\Notification\Exceptions\ChannelException;
use Marko\Notification\Exceptions\NotificationException;
use Marko\Notification\NotificationSender;
use Marko\Queue\Job;

/**
 * A payload stored by 0.16 holds the removed private container property. Without the attribute PHP reports a
 * deprecation for that dynamic property when it loads the job.
 */
#[AllowDynamicProperties]
class SendNotificationJob extends Job
{
    public function __construct(
        /** @var NotifiableInterface|array<NotifiableInterface> */
        public readonly NotifiableInterface|array $notifiables,
        public readonly NotificationInterface $notification,
        public readonly ?string $channel = null,
    ) {}

    /**
     * @throws NotificationException|ChannelException
     */
    public function handle(
        NotificationSender $sender,
    ): void {
        // A payload stored before jobs had a channel leaves the property uninitialized when it is loaded,
        // and reading it directly throws an Error. Such a job sends on every channel, as it always did.
        $channel = $this->channel ?? null;

        if ($channel === null) {
            $sender->send($this->notifiables, $this->notification);

            return;
        }

        $sender->sendOn($this->notifiables, $this->notification, $channel);
    }
}
