<?php

declare(strict_types=1);

use Marko\Cache\Redis\Config\RedisCacheConfig;
use Marko\Config\ConfigHydrator;
use Marko\Testing\Fake\FakeConfigRepository;

describe('RedisCacheConfig', function (): void {
    it('hydrates RedisCacheConfig from the shipped config file', function (): void {
        $configFile = require dirname(__DIR__, 2) . '/config/cache-redis.php';
        $values = [];

        foreach ($configFile as $key => $value) {
            $values["cache-redis.$key"] = $value;
        }

        $config = new ConfigHydrator(new FakeConfigRepository($values))->hydrate(RedisCacheConfig::class);

        expect($config->connection)->toBe($configFile['connection'])
            ->and($config->prefix)->toBe($configFile['prefix']);
    });
});
