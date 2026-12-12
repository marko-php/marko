<?php

declare(strict_types=1);

namespace Marko\Notification\Tests\Fixtures;

use Marko\Mail\Message;
use Marko\Notification\Contracts\NotifiableInterface;
use Marko\Notification\Contracts\NotificationInterface;

/**
 * The notification inside the payload in StoredNotificationJobPayloads. Its shape must stay as it was when
 * the payload was captured: one public readonly string property, text.
 */
readonly class StoredNotification implements NotificationInterface
{
    public function __construct(
        public string $text,
    ) {}

    /** @return array<string> */
    public function channels(
        NotifiableInterface $notifiable,
    ): array {
        return ['mail'];
    }

    public function toMail(
        NotifiableInterface $notifiable,
    ): Message {
        return new Message();
    }

    /** @return array<string, mixed> */
    public function toDatabase(
        NotifiableInterface $notifiable,
    ): array {
        return ['text' => $this->text];
    }
}
