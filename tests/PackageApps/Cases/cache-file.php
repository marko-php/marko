<?php

declare(strict_types=1);

use Marko\Cache\Contracts\CacheInterface;
use Marko\Cache\Contracts\LockFactoryInterface;
use Marko\Cache\Contracts\LockStoreInterface;
use Marko\Cache\File\Driver\FileCacheDriver;
use Marko\Cache\File\Lock\FileLockStore;
use Marko\Cache\Lock\LockScope;
use Marko\Core\Application;
use Marko\Tests\PackageApps\PackageCase;
use Time\Duration;

return new PackageCase(
    env: ['ENCRYPTION_KEY' => 'cGFja2FnZS1hcHAtY2FjaGUta2V5LTMyLWJ5dGVzISE='],
    use: function (Application $app): void {
        $cache = $app->container->get(CacheInterface::class);

        $cache->set('settings.theme', ['color' => 'green'], Duration::fromHours(1));

        $files = glob(getcwd() . '/storage/cache/*.cache') ?: [];

        expect($cache)->toBeInstanceOf(FileCacheDriver::class)
            ->and($app->container->get(LockStoreInterface::class))->toBeInstanceOf(FileLockStore::class)
            ->and($cache->get('settings.theme'))->toBe(['color' => 'green'])
            ->and($files)->toHaveCount(1)
            ->and(file_get_contents($files[0]))->toContain('green');

        $locks = $app->container->get(LockFactoryInterface::class);
        $first = $locks->create('pipeline:7', Duration::fromMinutes(1));
        $second = $locks->create('pipeline:7', Duration::fromMinutes(1));

        $heldFirst = $first->acquire();
        $heldSecond = $second->acquire();
        $releasedBySecond = $second->release();
        $releasedByFirst = $first->release();

        expect($locks->scope())->toBe(LockScope::Host)
            ->and($heldFirst)->toBeTrue()
            ->and($heldSecond)->toBeFalse()
            ->and($releasedBySecond)->toBeFalse()
            ->and($releasedByFirst)->toBeTrue()
            ->and($second->acquire())->toBeTrue();
    },
);
