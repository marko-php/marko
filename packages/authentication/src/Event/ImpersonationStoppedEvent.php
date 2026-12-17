<?php

declare(strict_types=1);

namespace Marko\Authentication\Event;

use Marko\Authentication\AuthenticatableInterface;
use Marko\Core\Event\Event;

/**
 * An impersonation ended by an action: stopImpersonating(), logout(), or a login that
 * replaced it. A session that went stale ends it without an event.
 *
 * The target is null when the account was deleted meanwhile.
 */
class ImpersonationStoppedEvent extends Event
{
    public function __construct(
        public readonly AuthenticatableInterface $impersonator,
        public readonly ?AuthenticatableInterface $target,
        public readonly string $guard,
    ) {}

    public function getImpersonator(): AuthenticatableInterface
    {
        return $this->impersonator;
    }

    public function getTarget(): ?AuthenticatableInterface
    {
        return $this->target;
    }

    public function getGuard(): string
    {
        return $this->guard;
    }
}
