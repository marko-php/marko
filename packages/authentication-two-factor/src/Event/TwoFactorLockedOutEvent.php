<?php

declare(strict_types=1);

namespace Marko\AuthenticationTwoFactor\Event;

use Marko\AuthenticationTwoFactor\Contracts\TwoFactorAuthenticatableInterface;
use Marko\Core\Event\Event;
use Time\Duration;

/**
 * Dispatched when too many wrong two-factor codes lock a user out of the
 * challenge on a guard. Apps can use it to warn the user that someone with
 * their password is guessing codes.
 */
class TwoFactorLockedOutEvent extends Event
{
    public function __construct(
        public readonly TwoFactorAuthenticatableInterface $user,
        public readonly string $guard,
        public readonly Duration $lockout,
    ) {}

    public function getUser(): TwoFactorAuthenticatableInterface
    {
        return $this->user;
    }

    public function getGuard(): string
    {
        return $this->guard;
    }

    public function getLockout(): Duration
    {
        return $this->lockout;
    }
}
