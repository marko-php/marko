<?php

declare(strict_types=1);

use Marko\Broadcasting\BroadcasterInterface;
use Marko\Broadcasting\Exceptions\BroadcastException;
use Marko\Core\Application;
use Marko\PubSub\Exceptions\PubSubException;
use Marko\Tests\PackageApps\PackageCase;

// Server driver: the case checks the wiring and the failure against a closed Redis port, not a real
// Redis. It keeps amphp's default three attempts, so the failure takes about 6 seconds.
return new PackageCase(
    with: ['pubsub-redis'],
    env: [
        'PUBSUB_REDIS_HOST' => '127.0.0.1',
        'PUBSUB_REDIS_PORT' => '1',
        'PUBSUB_REDIS_SCHEME' => 'tcp',
        'PUBSUB_REDIS_PASSWORD' => 'pubsub-redis-secret-0a1b2c3d',
    ],
    use: function (Application $app): void {
        $broadcaster = $app->container->get(BroadcasterInterface::class);
        $failure = null;

        try {
            $broadcaster->broadcast('orders', 'order.shipped', ['id' => 7]);
        } catch (BroadcastException $exception) {
            $failure = $exception;
        }

        $previous = $failure?->getPrevious();

        expect($failure)->toBeInstanceOf(BroadcastException::class)
            ->and($failure->getMessage())->toContain("'orders'")
            ->and($previous)->toBeInstanceOf(PubSubException::class)
            ->and($previous->getContext())->toContain('failed: 127.0.0.1:1: ');
    },
);
