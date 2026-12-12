<?php

declare(strict_types=1);

namespace Marko\Notification\Tests\Fixtures;

use Marko\Notification\Contracts\NotifiableInterface;
use Marko\Notification\Contracts\NotificationClaimStoreInterface;
use RuntimeException;

class InMemoryClaimStore implements NotificationClaimStoreInterface
{
    /** @var array<string, true> */
    public array $claims = [];

    /** @var list<string> Every call, as "claim:key:notifiable id:channel" or "release:..." */
    public array $calls = [];

    public bool $failNextRelease = false;

    public ?string $failClaimForId = null;

    public function claim(
        string $onceKey,
        NotifiableInterface $notifiable,
        string $channel,
    ): bool {
        $this->calls[] = "claim:$onceKey:" . $notifiable->getNotifiableId() . ":$channel";

        if ($this->failClaimForId === (string) $notifiable->getNotifiableId()) {
            throw new RuntimeException('Claim store is down');
        }

        $claim = $this->claimKey($onceKey, $notifiable, $channel);

        if (isset($this->claims[$claim])) {
            return false;
        }

        $this->claims[$claim] = true;

        return true;
    }

    public function release(
        string $onceKey,
        NotifiableInterface $notifiable,
        string $channel,
    ): void {
        $this->calls[] = "release:$onceKey:" . $notifiable->getNotifiableId() . ":$channel";

        if ($this->failNextRelease) {
            $this->failNextRelease = false;

            throw new RuntimeException('Release failed');
        }

        unset($this->claims[$this->claimKey($onceKey, $notifiable, $channel)]);
    }

    private function claimKey(
        string $onceKey,
        NotifiableInterface $notifiable,
        string $channel,
    ): string {
        return implode('|', [$onceKey, $notifiable->getNotifiableType(), $notifiable->getNotifiableId(), $channel]);
    }
}
