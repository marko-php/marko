<?php

declare(strict_types=1);

namespace Marko\Queue\Tests\Fixtures;

/**
 * The observer named in the payload of StoredAsyncObserverJobPayloads.
 */
class StoredAsyncObserver
{
    /** @var list<StoredObserverEvent> The events handled since the last reset */
    public static array $handled = [];

    /** @noinspection PhpUnused - Invoked via reflection */
    public function handle(
        StoredObserverEvent $event,
    ): void {
        self::$handled[] = $event;
    }
}
