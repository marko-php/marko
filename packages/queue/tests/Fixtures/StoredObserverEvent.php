<?php

declare(strict_types=1);

namespace Marko\Queue\Tests\Fixtures;

use Marko\Core\Event\Event;

/**
 * The event inside the payload of StoredAsyncObserverJobPayloads. Its property is part of that payload:
 * do not rename or retype it.
 */
class StoredObserverEvent extends Event
{
    public function __construct(
        public readonly string $orderId,
    ) {}
}
