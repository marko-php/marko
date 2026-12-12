<?php

declare(strict_types=1);

namespace Marko\Notification\Database\Exceptions;

use Marko\Notification\Exceptions\NotificationException;

class InvalidLimitException extends NotificationException
{
    public static function belowOne(
        int $limit,
    ): self {
        return new self(
            message: "Invalid notification limit: $limit",
            context: 'While reading the latest notifications of a notifiable, where the limit must be 1 or greater',
            suggestion: 'Pass a limit of 1 or more to latest(). SQLite reads a negative LIMIT as no limit, so the repository refuses it',
        );
    }
}
