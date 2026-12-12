<?php

declare(strict_types=1);

use Marko\Broadcasting\BroadcasterInterface;
use Marko\Broadcasting\Exceptions\BroadcastException;
use Marko\Broadcasting\Pusher\Driver\PusherBroadcaster;
use Marko\Core\Application;
use Marko\Tests\PackageApps\PackageCase;

// Server driver: the case checks the wiring and the failure against a closed port. No test of the
// integration-services group publishes to a real Pusher server.
return new PackageCase(
    with: ['http-guzzle', 'session-file', 'cache-array'],
    env: [
        'PUSHER_APP_ID' => 'app-id',
        'PUSHER_APP_KEY' => 'app-key',
        'PUSHER_APP_SECRET' => 'pusher-secret-0a1b2c3d4e5f',
        'PUSHER_HOST' => '127.0.0.1',
        'PUSHER_PORT' => '1',
        'PUSHER_SCHEME' => 'http',
    ],
    use: function (Application $app): void {
        $broadcaster = $app->container->get(BroadcasterInterface::class);
        $failure = null;

        try {
            $broadcaster->broadcast('orders', 'order.shipped', ['id' => 7]);
        } catch (BroadcastException $exception) {
            $failure = $exception;
        }

        expect($broadcaster)->toBeInstanceOf(PusherBroadcaster::class)
            ->and($failure)->toBeInstanceOf(BroadcastException::class)
            ->and($failure->getMessage())->toContain("'orders'")
            ->and($failure->getContext())->toContain('127.0.0.1')
            ->and($failure->getMessage() . $failure->getContext() . $failure->getSuggestion())
            ->not->toContain('pusher-secret-0a1b2c3d4e5f');
    },
);
