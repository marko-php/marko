<?php

declare(strict_types=1);

namespace Marko\Notification\Exceptions;

use Marko\Core\Exceptions\MarkoException;
use Marko\Notification\Contracts\NotificationClaimStoreInterface;
use Throwable;

class NotificationException extends MarkoException
{
    public static function unknownChannel(
        string $channel,
    ): self {
        return new self(
            message: "Unknown notification channel '$channel'.",
            context: "Attempted to send a notification via channel '$channel' but it is not registered.",
            suggestion: 'Register the channel with NotificationManager::register() or check the channel name for typos. Available channels are registered during module boot.',
        );
    }

    public static function notABatchChannel(
        string $channel,
        string $class,
    ): self {
        return new self(
            message: "Notification channel '$channel' is registered as a batch channel but $class does not implement BatchChannelInterface.",
            context: "NotificationManager::register() was called with batch: true for '$channel', so a queued notification would send all its recipients in one job.",
            suggestion: "Remove batch: true from the register() call for '$channel', or make $class implement BatchChannelInterface.",
        );
    }

    public static function noQueueAvailable(): self
    {
        return new self(
            message: 'No queue implementation available for queued notifications.',
            context: 'Attempted to queue a notification but QueueInterface is not bound in the container.',
            suggestion: 'Install a queue driver: composer require marko/queue-sync or marko/queue-database',
        );
    }

    public static function noClaimStore(
        string $notificationClass,
    ): self {
        $interface = NotificationClaimStoreInterface::class;

        return new self(
            message: "No $interface is bound, so $notificationClass cannot be sent once.",
            context: "$notificationClass implements OnceNotificationInterface, which needs a store that remembers what was already sent.",
            suggestion: "Run composer require marko/notification-database, or bind your own implementation of $interface.",
        );
    }

    public static function emptyOnceKey(
        string $notificationClass,
    ): self {
        return new self(
            message: "$notificationClass::onceKey() returned an empty key.",
            context: 'An empty key would make every notification of this kind the same notification for a recipient.',
            suggestion: 'Return a key that starts with a name, for example order-shipped:42.',
        );
    }

    public static function claimNotReleased(
        string $channel,
        string $onceKey,
        Throwable $sendError,
        Throwable $releaseError,
    ): self {
        return new self(
            message: "The claim '$onceKey' on channel '$channel' could not be released after a failed send.",
            context: 'The send failed with: ' . rtrim($sendError->getMessage(), '.')
                . '. Releasing the claim then failed with: ' . rtrim($releaseError->getMessage(), '.') . '.',
            suggestion: 'The notification is not sent again until the claim is deleted or expires, unless the claim was made in a database transaction that is rolled back: then the claim is gone too. On PostgreSQL a failed query aborts the open transaction, so the release fails as well.',
            previous: $sendError,
        );
    }

    public static function sendFailed(
        string $channel,
        string $reason,
    ): self {
        return new self(
            message: "Notification delivery failed on channel '$channel'.",
            context: "The '$channel' channel encountered an error: $reason",
            suggestion: 'Check the channel configuration and ensure the underlying service (mail server, database, etc.) is available.',
        );
    }
}
