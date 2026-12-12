<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\PubSub\Exceptions\PubSubException;
use Marko\PubSub\Message;
use Marko\PubSub\PublisherInterface;
use Marko\PubSub\SubscriberInterface;
use Marko\Tests\PackageApps\PackageCase;

// Server driver: the case checks the wiring and the failure against a closed port. The live tests of the
// integration-services group (packages/pubsub-pgsql/tests/Integration) run against a real server.
return new PackageCase(
    env: [
        'PUBSUB_PGSQL_HOST' => '127.0.0.1',
        'PUBSUB_PGSQL_PORT' => '1',
        'PUBSUB_PGSQL_PASSWORD' => 'pgsql-secret-4e5f6a7b8c9d',
    ],
    use: function (Application $app): void {
        $failures = [];

        foreach (['publish', 'subscribe'] as $operation) {
            try {
                if ($operation === 'publish') {
                    $app->container->get(PublisherInterface::class)->publish(
                        'orders',
                        new Message('orders', 'shipped'),
                    );
                } else {
                    $app->container->get(SubscriberInterface::class)->subscribe('orders');
                }
            } catch (PubSubException $exception) {
                $failures[$operation] = $exception;
            }
        }

        expect($failures)->toHaveKeys(['publish', 'subscribe']);

        foreach ($failures as $failure) {
            $reported = $failure->getMessage() . $failure->getContext() . $failure->getSuggestion()
                . $failure->getPrevious()?->getMessage();

            expect($failure->getContext())->toContain('failed: 127.0.0.1:1: ')
                ->and($reported)->not->toContain('pgsql-secret-4e5f6a7b8c9d');
        }
    },
    requiresExtension: 'pgsql',
);
