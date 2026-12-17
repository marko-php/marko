<?php

declare(strict_types=1);

namespace Marko\Authentication\Tests\Fixtures;

use Closure;
use Marko\Core\Event\Event;
use Marko\Testing\Fake\FakeEventDispatcher;

/**
 * A dispatcher that runs a callback before it records an event, standing in for an observer
 * that asks the guard something or throws.
 */
class ImpersonationEventDispatcher extends FakeEventDispatcher
{
    public ?Closure $beforeDispatch = null;

    public function dispatch(
        Event $event,
    ): void {
        if ($this->beforeDispatch !== null) {
            ($this->beforeDispatch)($event);
        }

        parent::dispatch($event);
    }
}
