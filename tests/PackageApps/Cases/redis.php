<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Core\Support\ErrorCapture;
use Marko\Redis\Exceptions\RedisConnectionException;
use Marko\Redis\RedisConnectionFactoryInterface;
use Marko\Tests\PackageApps\PackageCase;

/*
 * A server driver: the case needs no Redis server and proves the wiring up to the connection. Nothing listens on
 * port 1, so the first call that needs the server fails with the documented exception.
 */
return new PackageCase(
    env: [
        'REDIS_HOST' => '127.0.0.1',
        'REDIS_PORT' => '1',
        'REDIS_SCHEME' => 'tcp',
    ],
    use: function (Application $app): void {
        $connection = $app->container->get(RedisConnectionFactoryInterface::class)->connection('default');
        $failure = null;

        try {
            ErrorCapture::run($warning, fn (): mixed => $connection->client());
        } catch (RedisConnectionException $e) {
            $failure = $e;
        }

        expect($failure)->toBeInstanceOf(RedisConnectionException::class)
            ->and($failure->getMessage())->toContain('Could not connect to Redis at 127.0.0.1:1')
            ->and($failure->getSuggestion())->toContain('config/redis.php')
            ->and($connection->isConnected())->toBeFalse();
    },
);
