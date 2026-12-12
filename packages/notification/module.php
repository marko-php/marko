<?php

declare(strict_types=1);

use Marko\Core\Container\ContainerInterface;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Mail\Contracts\MailerInterface;
use Marko\Notification\Channel\DatabaseChannel;
use Marko\Notification\Channel\MailChannel;
use Marko\Notification\Config\NotificationConfig;
use Marko\Notification\Contracts\ChannelInterface;
use Marko\Notification\Contracts\NotificationClaimStoreInterface;
use Marko\Notification\Contracts\NotificationSenderInterface;
use Marko\Notification\NotificationManager;
use Marko\Notification\NotificationSender;
use Marko\Queue\QueueInterface;

return [
    'enabled' => true,
    'bindings' => [
        NotificationConfig::class => NotificationConfig::class,
        NotificationManager::class => NotificationManager::class,
        NotificationSender::class => NotificationSender::class,
        NotificationSenderInterface::class => NotificationSender::class,
    ],
    'singletons' => [
        NotificationManager::class,
    ],
    'arguments' => [
        NotificationSender::class => [
            // Null without a queue driver, so send() works and queue() throws NotificationException.
            'queue' => static fn (ContainerInterface $container): ?QueueInterface => $container->has(
                QueueInterface::class,
            )
                ? $container->get(QueueInterface::class)
                : null,
            // Null without a claim store. A once notification then throws NotificationException, naming
            // the interface. Without this entry the container would try to build the interface itself.
            'notificationClaimStore' => static fn (ContainerInterface $container): ?NotificationClaimStoreInterface => $container->has(
                NotificationClaimStoreInterface::class,
            )
                ? $container->get(NotificationClaimStoreInterface::class)
                : null,
        ],
    ],
    'boot' => function (ContainerInterface $container): void {
        $manager = $container->get(NotificationManager::class);

        // Channels are registered as closures because resolving one can open a connection
        // (SMTP, database), which must not happen while booting.

        // Register mail channel if mailer is available
        if ($container->has(MailerInterface::class)) {
            $manager->register('mail', static fn (): ChannelInterface => $container->get(MailChannel::class));
        }

        // Register database channel if connection is available
        if ($container->has(ConnectionInterface::class)) {
            $manager->register(
                'database',
                static fn (): ChannelInterface => $container->get(DatabaseChannel::class),
                batch: true,
            );
        }
    },
];
