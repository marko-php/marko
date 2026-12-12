<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Notification\Contracts\NotificationSenderInterface;
use Marko\Notification\Database\Repository\NotificationRepositoryInterface;
use Marko\Notification\Database\Repository\ReadState;
use Marko\Tests\PackageApps\PackageCase;
use PackageApps\NotificationDatabase\OrderShippedNotification;
use PackageApps\NotificationDatabase\RefundIssuedNotification;
use PackageApps\NotificationDatabase\Shopper;

return new PackageCase(
    with: ['database-sqlite'],
    files: [
        'config/database.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            return [
                'driver' => 'sqlite',
                'database' => 'storage/database.sqlite',
            ];
            PHP,
        ...packageAppModule('PackageApps\\NotificationDatabase\\'),
        'app/package-app/src/Shopper.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\NotificationDatabase;

            use Marko\Notification\Contracts\NotifiableInterface;

            readonly class Shopper implements NotifiableInterface
            {
                public function __construct(
                    private int $id,
                ) {}

                public function routeNotificationFor(
                    string $channel,
                ): null {
                    return null;
                }

                public function getNotifiableId(): int
                {
                    return $this->id;
                }

                public function getNotifiableType(): string
                {
                    return self::class;
                }
            }
            PHP,
        'app/package-app/src/OrderShippedNotification.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\NotificationDatabase;

            use Marko\Mail\Message;
            use Marko\Notification\Contracts\NotifiableInterface;
            use Marko\Notification\Contracts\NotificationInterface;

            readonly class OrderShippedNotification implements NotificationInterface
            {
                public function __construct(
                    private string $trackingNumber,
                ) {}

                public function channels(
                    NotifiableInterface $notifiable,
                ): array {
                    return ['database'];
                }

                public function toMail(
                    NotifiableInterface $notifiable,
                ): Message {
                    return Message::create();
                }

                public function toDatabase(
                    NotifiableInterface $notifiable,
                ): array {
                    return [
                        'title' => 'Order Shipped',
                        'tracking_number' => $this->trackingNumber,
                    ];
                }
            }
            PHP,
        'app/package-app/src/RefundIssuedNotification.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\NotificationDatabase;

            use Marko\Mail\Message;
            use Marko\Notification\Contracts\NotifiableInterface;
            use Marko\Notification\Contracts\OnceNotificationInterface;

            readonly class RefundIssuedNotification implements OnceNotificationInterface
            {
                public function channels(
                    NotifiableInterface $notifiable,
                ): array {
                    return ['database'];
                }

                public function toMail(
                    NotifiableInterface $notifiable,
                ): Message {
                    return Message::create();
                }

                public function toDatabase(
                    NotifiableInterface $notifiable,
                ): array {
                    return ['title' => 'Refund Issued'];
                }

                public function onceKey(
                    NotifiableInterface $notifiable,
                ): string {
                    return 'refund-issued:' . $notifiable->getNotifiableId();
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        migratePackageApp($app);

        $sender = $app->container->get(NotificationSenderInterface::class);
        $repository = $app->container->get(NotificationRepositoryInterface::class);
        $shopper = new Shopper(5);
        $otherShopper = new Shopper(6);

        $sender->send($shopper, new OrderShippedNotification('TRACK-9'));

        $unread = $repository->paginate($shopper, readState: ReadState::Unread);
        $notification = $unread->items()[0];

        expect($unread->items())->toHaveCount(1)
            ->and($unread->total())->toBe(1)
            ->and($unread->perPage())->toBe(15)
            ->and($notification->type)->toBe(OrderShippedNotification::class)
            ->and($notification->notifiableId)->toBe('5')
            ->and(json_decode($notification->data, true))->toBe(
                ['title' => 'Order Shipped', 'tracking_number' => 'TRACK-9'],
            )
            ->and($notification->readAt)->toBeNull()
            ->and($repository->unreadCount($shopper))->toBe(1)
            ->and($repository->unreadCount($shopper, OrderShippedNotification::class))->toBe(1)
            ->and($repository->unreadCount($shopper, 'App\\Notification\\Missing'))->toBe(0)
            ->and($repository->paginate($shopper, type: 'App\\Notification\\Missing')->items())->toBeEmpty()
            ->and($repository->latest($shopper, 5, type: OrderShippedNotification::class))->toHaveCount(1)
            ->and($repository->paginate($otherShopper)->items())->toBeEmpty();

        $marked = $repository->markAsReadFor($shopper, $notification->id);
        $latest = $repository->latest($shopper, 5);

        expect($marked)->toBeTrue()
            ->and($repository->paginate($shopper, readState: ReadState::Unread)->items())->toBeEmpty()
            ->and($repository->unreadCount($shopper))->toBe(0)
            ->and($latest)->toHaveCount(1)
            ->and($latest[0]->readAt)->not->toBeNull();

        $refundShopper = new Shopper(7);
        $sender->send($refundShopper, new RefundIssuedNotification());
        $sender->send($refundShopper, new RefundIssuedNotification());

        expect($repository->unreadCount($refundShopper))->toBe(1);
    },
);
