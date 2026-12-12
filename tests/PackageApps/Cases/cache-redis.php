<?php

declare(strict_types=1);

use Marko\Cache\Contracts\CacheInterface;
use Marko\Cache\Contracts\LockFactoryInterface;
use Marko\Cache\Redis\Driver\RedisCacheDriver;
use Marko\Core\Application;
use Marko\Core\Support\ErrorCapture;
use Marko\Redis\Exceptions\RedisConnectionException;
use Marko\Tests\PackageApps\PackageCase;
use Time\Duration;

/*
 * A server driver: the case needs no Redis server and proves the wiring up to the connection. Nothing listens on
 * port 1, so the first call that needs the server fails with the documented exception.
 */
return new PackageCase(
    env: [
        'ENCRYPTION_KEY' => base64_encode(str_repeat('k', 32)),
        'REDIS_HOST' => '127.0.0.1',
        'REDIS_PORT' => '1',
        'REDIS_SCHEME' => 'tcp',
    ],
    use: function (Application $app): void {
        $cache = $app->container->get(CacheInterface::class);
        $lock = $app->container->get(LockFactoryInterface::class)->create('package-app', Duration::fromMinutes(1));

        $read = null;
        $acquired = null;

        try {
            ErrorCapture::run($warning, fn (): mixed => $cache->get('settings'));
        } catch (RedisConnectionException $e) {
            $read = $e;
        }

        try {
            ErrorCapture::run($warning, fn (): bool => $lock->acquire());
        } catch (RedisConnectionException $e) {
            $acquired = $e;
        }

        expect($cache)->toBeInstanceOf(RedisCacheDriver::class)
            ->and($read)->toBeInstanceOf(RedisConnectionException::class)
            ->and($read->getMessage())->toContain('Could not connect to Redis at 127.0.0.1:1')
            ->and($acquired)->toBeInstanceOf(RedisConnectionException::class)
            ->and($acquired->getMessage())->toContain('Could not connect to Redis at 127.0.0.1:1');
    },
);
