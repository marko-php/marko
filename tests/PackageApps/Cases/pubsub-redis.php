<?php

declare(strict_types=1);

use function Amp\async;

use Amp\TimeoutCancellation;
use Marko\Core\Application;
use Marko\PubSub\Exceptions\PubSubException;
use Marko\PubSub\Message;
use Marko\PubSub\PublisherInterface;
use Marko\PubSub\SubscriberInterface;
use Marko\Tests\PackageApps\PackageCase;

// Server driver: the case checks the wiring and the failure against a closed port, not a real Redis.
// It keeps amphp's default three attempts, so each failure takes about 6 seconds.
return new PackageCase(
    env: [
        'PUBSUB_REDIS_HOST' => '127.0.0.1',
        'PUBSUB_REDIS_PORT' => '1',
        'PUBSUB_REDIS_SCHEME' => 'tcp',
        'PUBSUB_REDIS_PASSWORD' => 'pubsub-redis-secret-0a1b2c3d',
    ],
    use: function (Application $app): void {
        $published = null;
        $subscribed = null;

        try {
            $app->container->get(PublisherInterface::class)->publish('orders', new Message('orders', 'payload'));
        } catch (PubSubException $exception) {
            $published = $exception;
        }

        try {
            async(static function () use ($app): void {
                foreach ($app->container->get(SubscriberInterface::class)->subscribe('orders') as $unused) {
                    // The loop ends in the exception
                }
            })->await(new TimeoutCancellation(30.0, 'The subscription did not report the unreachable server'));
        } catch (PubSubException $exception) {
            $subscribed = $exception;
        }

        $reported = $published?->getMessage() . $published?->getContext() . $published?->getSuggestion()
            . $published?->getPrevious()?->getMessage() . $subscribed?->getMessage() . $subscribed?->getContext()
            . $subscribed?->getSuggestion() . $subscribed?->getPrevious()?->getMessage();

        expect($published)->toBeInstanceOf(PubSubException::class)
            ->and($published->getContext())->toContain('failed: 127.0.0.1:1: ')
            ->and($subscribed)->toBeInstanceOf(PubSubException::class)
            ->and($subscribed->getContext())->toContain('failed: 127.0.0.1:1: ')
            ->and($reported)->not->toContain('pubsub-redis-secret-0a1b2c3d');
    },
);
