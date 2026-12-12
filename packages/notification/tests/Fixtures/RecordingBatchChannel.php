<?php

declare(strict_types=1);

namespace Marko\Notification\Tests\Fixtures;

use Marko\Notification\Contracts\BatchChannelInterface;
use Marko\Notification\Contracts\NotifiableInterface;
use Marko\Notification\Contracts\NotificationInterface;

class RecordingBatchChannel extends RecordingChannel implements BatchChannelInterface
{
    /** @var list<list<int|string>> The ids of every sendMany() call */
    public array $batches = [];

    /**
     * @param array<NotifiableInterface> $notifiables
     */
    public function sendMany(
        array $notifiables,
        NotificationInterface $notification,
    ): void {
        $this->failOnce();

        $ids = array_map(
            fn (NotifiableInterface $notifiable): int|string => $notifiable->getNotifiableId(),
            $notifiables,
        );

        $this->batches[] = $ids;
        array_push($this->delivered, ...$ids);
    }
}
