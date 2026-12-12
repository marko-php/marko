<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Notification\Contracts\NotificationSenderInterface;
use Marko\Notification\Database\Repository\NotificationRepositoryInterface;
use Marko\Tests\PackageApps\PackageCase;
use PackageApps\NotificationDatabase\OrderShippedNotification;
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
    ],
    use: function (Application $app): void {
        migratePackageApp($app);

        $sender = $app->container->get(NotificationSenderInterface::class);
        $repository = $app->container->get(NotificationRepositoryInterface::class);
        $shopper = new Shopper(5);
        $otherShopper = new Shopper(6);

        $sender->send($shopper, new OrderShippedNotification('TRACK-9'));

        $unread = $repository->unread($shopper);

        expect($unread)->toHaveCount(1)
            ->and($unread[0]->type)->toBe(OrderShippedNotification::class)
            ->and($unread[0]->notifiableId)->toBe('5')
            ->and(json_decode($unread[0]->data, true))->toBe(
                ['title' => 'Order Shipped', 'tracking_number' => 'TRACK-9'],
            )
            ->and($unread[0]->readAt)->toBeNull()
            ->and($repository->unreadCount($shopper))->toBe(1)
            ->and($repository->unread($otherShopper))->toBeEmpty();

        $marked = $repository->markAsReadFor($shopper, $unread[0]->id);
        $all = $repository->forNotifiable($shopper);

        expect($marked)->toBeTrue()
            ->and($repository->unread($shopper))->toBeEmpty()
            ->and($repository->unreadCount($shopper))->toBe(0)
            ->and($all)->toHaveCount(1)
            ->and($all[0]->readAt)->not->toBeNull();
    },
);
