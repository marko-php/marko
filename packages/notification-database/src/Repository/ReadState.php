<?php

declare(strict_types=1);

namespace Marko\Notification\Database\Repository;

enum ReadState: string
{
    /** Read and unread notifications. */
    case All = 'all';

    /** Notifications that have no read_at. */
    case Unread = 'unread';

    /** Notifications that have a read_at. */
    case Read = 'read';
}
