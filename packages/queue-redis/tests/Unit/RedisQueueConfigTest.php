<?php

declare(strict_types=1);

use Marko\Config\ConfigHydrator;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Queue\Redis\RedisQueueConfig;
use Marko\Testing\Fake\FakeConfigRepository;
use Time\Duration;

/**
 * The values of the shipped config file, keyed the way the config repository holds them.
 *
 * @return array<string, mixed>
 */
function shippedRedisQueueValues(): array
{
    $configFile = require dirname(__DIR__, 2) . '/config/queue-redis.php';
    $values = [];

    foreach ($configFile as $key => $value) {
        $values["queue-redis.$key"] = $value;
    }

    return $values;
}

describe('RedisQueueConfig', function (): void {
    it('hydrates the connection and the prefix from the shipped config file', function (): void {
        $configFile = require dirname(__DIR__, 2) . '/config/queue-redis.php';

        $config = new ConfigHydrator(new FakeConfigRepository(shippedRedisQueueValues()))
            ->hydrate(RedisQueueConfig::class);

        expect($config->connection)->toBe($configFile['connection'])
            ->and($config->prefix)->toBe($configFile['prefix'])
            ->and($config->blockFor)->toEqual(Duration::fromSeconds($configFile['block_for']));
    });

    it(
        'hydrates block_for as a Duration in seconds and names the key when it is negative or too large',
        function (): void {
            $hydrate = fn (int $blockFor): RedisQueueConfig => new ConfigHydrator(new FakeConfigRepository([
                ...shippedRedisQueueValues(),
                'queue-redis.block_for' => $blockFor,
            ]))->hydrate(RedisQueueConfig::class);

            expect($hydrate(5)->blockFor)->toEqual(Duration::fromSeconds(5))
                ->and($hydrate(0)->blockFor)->toEqual(Duration::fromSeconds(0))
                ->and(fn () => $hydrate(-1))->toThrow(InvalidDurationException::class, 'queue-redis.block_for')
                ->and(fn () => $hydrate(9223372036))->toThrow(
                    InvalidDurationException::class,
                    'queue-redis.block_for',
                );
        },
    );
});
