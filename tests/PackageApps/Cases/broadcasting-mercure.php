<?php

declare(strict_types=1);

use Marko\Broadcasting\BroadcasterInterface;
use Marko\Broadcasting\Exceptions\BroadcastException;
use Marko\Broadcasting\Mercure\Driver\MercureBroadcaster;
use Marko\Core\Application;
use Marko\Tests\PackageApps\PackageCase;

// Server driver: the case checks the wiring and the failure against a closed port. No test of the
// integration-services group publishes to a real Mercure hub.
return new PackageCase(
    with: ['http-guzzle', 'session-file', 'cache-array'],
    env: [
        'MERCURE_URL' => 'http://127.0.0.1:1/.well-known/mercure',
        'MERCURE_PUBLISHER_JWT_KEY' => 'mercure-publisher-key-0a1b2c3d4e5f6a7b',
    ],
    use: function (Application $app): void {
        $broadcaster = $app->container->get(BroadcasterInterface::class);
        $failure = null;

        try {
            $broadcaster->broadcast('orders', 'order.shipped', ['id' => 7]);
        } catch (BroadcastException $exception) {
            $failure = $exception;
        }

        $reported = $failure?->getMessage() . $failure?->getContext() . $failure?->getSuggestion()
            . $failure?->getPrevious()?->getMessage();

        expect($broadcaster)->toBeInstanceOf(MercureBroadcaster::class)
            ->and($failure)->toBeInstanceOf(BroadcastException::class)
            ->and($failure->getMessage())->toContain("'orders'")
            ->and($failure->getContext())->toContain('127.0.0.1')
            ->and($reported)->not->toContain('mercure-publisher-key-0a1b2c3d4e5f6a7b')
            ->not->toMatch('/eyJ[\w-]+\.[\w-]+\.[\w-]+/');
    },
);
