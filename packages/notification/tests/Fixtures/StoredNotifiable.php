<?php

declare(strict_types=1);

namespace Marko\Notification\Tests\Fixtures;

use Marko\Notification\Contracts\NotifiableInterface;

/**
 * The notifiable inside the payload in StoredNotificationJobPayloads. Its shape must stay as it was when
 * the payload was captured: one public readonly int property, id.
 */
readonly class StoredNotifiable implements NotifiableInterface
{
    public function __construct(
        public int $id,
    ) {}

    public function routeNotificationFor(
        string $channel,
    ): mixed {
        return "user-$this->id@example.com";
    }

    public function getNotifiableId(): int
    {
        return $this->id;
    }

    public function getNotifiableType(): string
    {
        return self::class;
    }
}
