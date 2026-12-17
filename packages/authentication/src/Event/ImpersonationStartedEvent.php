<?php

declare(strict_types=1);

namespace Marko\Authentication\Event;

use Marko\Authentication\AuthenticatableInterface;
use Marko\Core\Event\Event;

/**
 * An administrator started acting as another user of the same guard.
 *
 * It is dispatched instead of LoginEvent: nobody logged in, so LoginEvent observers
 * (login history, "new sign-in" mails) do not run for the target.
 */
class ImpersonationStartedEvent extends Event
{
    public function __construct(
        public readonly AuthenticatableInterface $impersonator,
        public readonly AuthenticatableInterface $target,
        public readonly string $guard,
    ) {}

    public function getImpersonator(): AuthenticatableInterface
    {
        return $this->impersonator;
    }

    public function getTarget(): AuthenticatableInterface
    {
        return $this->target;
    }

    public function getGuard(): string
    {
        return $this->guard;
    }
}
