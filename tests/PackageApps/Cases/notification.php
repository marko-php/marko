<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Notification\Exceptions\NotificationException;
use Marko\Tests\PackageApps\PackageCase;
use PackageApps\Notification\OrderNotifier;

// No queue driver is linked: send() works, and queue() throws NotificationException.
return new PackageCase(
    with: ['mail-log', 'log-file'],
    files: [
        ...packageAppModule('PackageApps\\Notification\\'),
        'app/package-app/src/Shopper.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Notification;

            use Marko\Notification\Contracts\NotifiableInterface;

            readonly class Shopper implements NotifiableInterface
            {
                public function __construct(
                    private int $id,
                    private string $email,
                ) {}

                public function routeNotificationFor(
                    string $channel,
                ): ?string {
                    return match ($channel) {
                        'mail' => $this->email,
                        default => null,
                    };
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

            namespace PackageApps\Notification;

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
                    return ['mail'];
                }

                public function toMail(
                    NotifiableInterface $notifiable,
                ): Message {
                    return Message::create()
                        ->from('orders@example.com', 'Store')
                        ->subject('Your order has shipped')
                        ->html("<p>Tracking: $this->trackingNumber</p>");
                }

                public function toDatabase(
                    NotifiableInterface $notifiable,
                ): array {
                    return [];
                }
            }
            PHP,
        'app/package-app/src/OrderNotifier.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Notification;

            use Marko\Notification\Contracts\NotificationSenderInterface;

            readonly class OrderNotifier
            {
                public function __construct(
                    private NotificationSenderInterface $notificationSender,
                ) {}

                public function ship(
                    string $email,
                    string $trackingNumber,
                ): void {
                    $this->notificationSender->send(
                        new Shopper(1, $email),
                        new OrderShippedNotification($trackingNumber),
                    );
                }

                public function shipLater(
                    string $email,
                    string $trackingNumber,
                ): void {
                    $this->notificationSender->queue(
                        new Shopper(1, $email),
                        new OrderShippedNotification($trackingNumber),
                    );
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        $notifier = $app->container->get(OrderNotifier::class);

        $notifier->ship('alice@example.com', 'TRACK-7');

        $files = glob(getcwd() . '/storage/logs/*.log') ?: [];
        $written = $files === [] ? '' : (string) file_get_contents($files[0]);

        expect($files)->toHaveCount(1)
            ->and($written)->toContain('app.INFO: Email sent')
            ->toContain('"to":["alice@example.com"]')
            ->toContain('"subject":"Your order has shipped"')
            ->and(fn () => $notifier->shipLater('alice@example.com', 'TRACK-8'))
            ->toThrow(NotificationException::class, 'No queue implementation available');
    },
);
