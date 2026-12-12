<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Tests\PackageApps\PackageCase;
use PackageApps\Amphp\Journal;
use Revolt\EventLoop;

// The app binds an in-memory subscriber that delivers one message and ends, and a handler that stops the loop.
return new PackageCase(
    env: ['AMPHP_CHANNELS' => 'orders,invoices'],
    files: [
        ...packageAppModule(
            'PackageApps\\Amphp\\',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                use Marko\Amphp\Command\MessageHandlerInterface;
                use Marko\PubSub\SubscriberInterface;
                use PackageApps\Amphp\Journal;
                use PackageApps\Amphp\SingleMessageSubscriber;
                use PackageApps\Amphp\StoppingHandler;

                return [
                    'bindings' => [
                        MessageHandlerInterface::class => StoppingHandler::class,
                        SubscriberInterface::class => SingleMessageSubscriber::class,
                    ],
                    'singletons' => [
                        Journal::class,
                    ],
                ];
                PHP,
        ),
        'app/package-app/src/Journal.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Amphp;

            class Journal
            {
                /** @var list<list<string>> */
                public array $subscribed = [];

                /** @var list<string> */
                public array $handled = [];
            }
            PHP,
        'app/package-app/src/SingleMessageSubscriber.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Amphp;

            use Generator;
            use Marko\PubSub\Message;
            use Marko\PubSub\SubscriberInterface;
            use Marko\PubSub\Subscription;
            use Time\Duration;

            readonly class SingleMessageSubscriber implements SubscriberInterface
            {
                public function __construct(
                    private Journal $journal,
                ) {}

                public function subscribe(
                    string ...$channels,
                ): Subscription {
                    $this->journal->subscribed[] = $channels;

                    return new readonly class ($channels[0]) implements Subscription
                    {
                        public function __construct(
                            private string $channel,
                        ) {}

                        public function getIterator(
                            ?Duration $idleAfter = null,
                        ): Generator {
                            yield new Message(channel: $this->channel, payload: '{"id":7}');
                        }

                        public function cancel(): void {}
                    };
                }

                public function psubscribe(
                    string ...$patterns,
                ): Subscription {
                    return $this->subscribe(...$patterns);
                }
            }
            PHP,
        'app/package-app/src/StoppingHandler.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Amphp;

            use Marko\Amphp\Command\MessageHandlerInterface;
            use Marko\PubSub\Message;
            use Revolt\EventLoop;

            readonly class StoppingHandler implements MessageHandlerInterface
            {
                public function __construct(
                    private Journal $journal,
                ) {}

                public function handle(
                    Message $message,
                ): void {
                    $this->journal->handled[] = $message->payload;

                    EventLoop::getDriver()->stop();
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        try {
            $result = runIntegrationCommand($app, 'pubsub:listen', ['--no-interaction']);
            $journal = $app->container->get(Journal::class);

            expect($result['exitCode'])->toBe(0, $result['output'])
                ->and($result['output'])->toContain('Starting pub/sub listener...')
                ->toContain('Listener stopped.')
                ->and($journal->subscribed)->toBe([['orders', 'invoices']])
                ->and($journal->handled)->toBe(['{"id":7}']);
        } finally {
            // The loop is shared by the whole process and the SIGINT callback keeps it alive
            foreach (EventLoop::getIdentifiers() as $identifier) {
                EventLoop::cancel($identifier);
            }
        }
    },
);
