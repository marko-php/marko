<?php

declare(strict_types=1);

namespace Marko\Notification\Database\Tests\Fixtures;

use Marko\Notification\Contracts\NotifiableInterface;

readonly class ClaimNotifiable implements NotifiableInterface
{
    public function __construct(
        private int|string $id = 7,
        private string $type = 'user',
    ) {}

    public function routeNotificationFor(
        string $channel,
    ): null {
        return null;
    }

    public function getNotifiableId(): int|string
    {
        return $this->id;
    }

    public function getNotifiableType(): string
    {
        return $this->type;
    }
}
