<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\PubSub\Message;
use Marko\PubSub\PublisherInterface;
use Marko\PubSub\SubscriberInterface;
use Marko\Tests\PackageApps\PackageCase;

// The package has interfaces only, so the app module binds a small in-memory driver, as the docs describe.
return new PackageCase(
    files: [
        ...packageAppModule(
            'PackageApps\\PubSub\\',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                use Marko\PubSub\PublisherInterface;
                use Marko\PubSub\SubscriberInterface;
                use PackageApps\PubSub\InMemoryBroker;
                use PackageApps\PubSub\InMemoryPublisher;
                use PackageApps\PubSub\InMemorySubscriber;

                return [
                    'bindings' => [
                        PublisherInterface::class => InMemoryPublisher::class,
                        SubscriberInterface::class => InMemorySubscriber::class,
                    ],
                    'singletons' => [
                        InMemoryBroker::class,
                    ],
                ];
                PHP,
        ),
        'app/package-app/src/InMemoryBroker.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\PubSub;

            use Marko\PubSub\Message;

            class InMemoryBroker
            {
                /** @var list<InMemorySubscription> */
                private array $subscriptions = [];

                public function add(
                    InMemorySubscription $subscription,
                ): void {
                    $this->subscriptions[] = $subscription;
                }

                public function deliver(
                    Message $message,
                ): void {
                    foreach ($this->subscriptions as $subscription) {
                        if ($subscription->listensTo($message->channel)) {
                            $subscription->receive($message);
                        }
                    }
                }
            }
            PHP,
        'app/package-app/src/InMemoryPublisher.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\PubSub;

            use Marko\PubSub\Message;
            use Marko\PubSub\PublisherInterface;

            readonly class InMemoryPublisher implements PublisherInterface
            {
                public function __construct(
                    private InMemoryBroker $broker,
                ) {}

                public function publish(
                    string $channel,
                    Message $message,
                ): void {
                    $this->broker->deliver($message);
                }
            }
            PHP,
        'app/package-app/src/InMemorySubscriber.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\PubSub;

            use Marko\PubSub\SubscriberInterface;
            use Marko\PubSub\Subscription;

            readonly class InMemorySubscriber implements SubscriberInterface
            {
                public function __construct(
                    private InMemoryBroker $broker,
                ) {}

                public function subscribe(
                    string ...$channels,
                ): Subscription {
                    $subscription = new InMemorySubscription($channels);
                    $this->broker->add($subscription);

                    return $subscription;
                }

                public function psubscribe(
                    string ...$patterns,
                ): Subscription {
                    return $this->subscribe(...$patterns);
                }
            }
            PHP,
        'app/package-app/src/InMemorySubscription.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\PubSub;

            use Generator;
            use Marko\PubSub\Message;
            use Marko\PubSub\Subscription;
            use Time\Duration;

            class InMemorySubscription implements Subscription
            {
                /** @var list<Message> */
                private array $inbox = [];

                private bool $cancelled = false;

                /**
                 * @param list<string> $channels
                 */
                public function __construct(
                    private readonly array $channels,
                ) {}

                public function listensTo(
                    string $channel,
                ): bool {
                    return !$this->cancelled
                        && in_array($channel, $this->channels, true);
                }

                public function receive(
                    Message $message,
                ): void {
                    $this->inbox[] = $message;
                }

                public function getIterator(
                    ?Duration $idleAfter = null,
                ): Generator {
                    while ($this->inbox !== []) {
                        yield array_shift($this->inbox);
                    }
                }

                public function cancel(): void
                {
                    $this->cancelled = true;
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        $publisher = $app->container->get(PublisherInterface::class);
        $subscriber = $app->container->get(SubscriberInterface::class);

        $orders = $subscriber->subscribe('orders');
        $invoices = $subscriber->subscribe('invoices');

        $publisher->publish('orders', new Message(channel: 'orders', payload: '{"id":7}'));

        $received = array_map(
            fn (Message $message): array => [$message->channel, $message->payload],
            iterator_to_array($orders->getIterator(), false),
        );

        expect($received)->toBe([['orders', '{"id":7}']])
            ->and(iterator_to_array($invoices->getIterator(), false))->toBeEmpty();
    },
);
