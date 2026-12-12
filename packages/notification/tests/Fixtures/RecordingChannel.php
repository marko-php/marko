<?php

declare(strict_types=1);

namespace Marko\Notification\Tests\Fixtures;

use Marko\Notification\Contracts\ChannelInterface;
use Marko\Notification\Contracts\NotifiableInterface;
use Marko\Notification\Contracts\NotificationInterface;
use RuntimeException;

class RecordingChannel implements ChannelInterface
{
    /** @var list<int|string> Ids of the notifiables that were delivered to */
    public array $delivered = [];

    public bool $failNext = false;

    public function send(
        NotifiableInterface $notifiable,
        NotificationInterface $notification,
    ): void {
        $this->failOnce();
        $this->delivered[] = $notifiable->getNotifiableId();
    }

    protected function failOnce(): void
    {
        if (!$this->failNext) {
            return;
        }

        $this->failNext = false;

        throw new RuntimeException('Delivery failed');
    }
}
