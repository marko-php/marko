<?php

declare(strict_types=1);

namespace Marko\Notification\Tests\Fixtures;

use Marko\Mail\Message;
use Marko\Notification\Contracts\NotifiableInterface;
use Marko\Notification\Contracts\OnceNotificationInterface;

readonly class OnceNotification implements OnceNotificationInterface
{
    /**
     * @param array<string> $channelNames
     */
    public function __construct(
        private string $key,
        private array $channelNames,
    ) {}

    public function onceKey(
        NotifiableInterface $notifiable,
    ): string {
        return $this->key;
    }

    public function channels(
        NotifiableInterface $notifiable,
    ): array {
        return $this->channelNames;
    }

    public function toMail(
        NotifiableInterface $notifiable,
    ): Message {
        return Message::create()->from('noreply@example.com')->subject('Order shipped');
    }

    public function toDatabase(
        NotifiableInterface $notifiable,
    ): array {
        return ['order' => 'shipped'];
    }
}
