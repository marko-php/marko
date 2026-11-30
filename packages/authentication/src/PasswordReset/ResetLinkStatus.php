<?php

declare(strict_types=1);

namespace Marko\Authentication\PasswordReset;

enum ResetLinkStatus: string
{
    /** A link was sent, or no user matched or the user was throttled (none of these is told apart). */
    case Sent = 'sent';

    /** The same credentials were used within authentication.password_reset.throttle_seconds. */
    case Throttled = 'throttled';
}
