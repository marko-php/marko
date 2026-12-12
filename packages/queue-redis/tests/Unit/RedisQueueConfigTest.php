<?php

declare(strict_types=1);

use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Queue\Redis\Exceptions\RedisQueueException;
use Marko\Queue\Redis\RedisQueueConfig;
use Marko\Testing\Fake\FakeConfigRepository;
use Time\Duration;

function createRedisQueueConfig(
    array $values = [],
): RedisQueueConfig {
    return new RedisQueueConfig(new FakeConfigRepository([
        'queue-redis.connection' => 'queue',
        'queue-redis.prefix' => 'app:',
        'queue-redis.block_for' => 5,
        ...$values,
    ]));
}

describe('RedisQueueConfig', function (): void {
    it('reads the connection name, key prefix and block time', function (): void {
        $config = createRedisQueueConfig();

        expect($config->connection())->toBe('queue')
            ->and($config->prefix())->toBe('app:')
            ->and($config->blockFor())->toEqual(Duration::fromSeconds(5));
    });

    it('returns queue-redis.block_for seconds as a Duration', function (): void {
        $config = createRedisQueueConfig(['queue-redis.block_for' => 3]);

        expect($config->blockFor())->toBeInstanceOf(Duration::class)
            ->and($config->blockFor())->toEqual(Duration::fromSeconds(3));
    });

    it('returns a zero Duration when block_for is 0', function (): void {
        expect(createRedisQueueConfig(['queue-redis.block_for' => 0])->blockFor())
            ->toEqual(Duration::fromSeconds(0));
    });

    it(
        'names queue-redis.block_for when its value is beyond the longest representable duration',
        function (): void {
            createRedisQueueConfig(['queue-redis.block_for' => 9223372036])->blockFor();
        },
    )->throws(InvalidDurationException::class, 'queue-redis.block_for');

    it('rejects a negative block_for loudly', function (): void {
        createRedisQueueConfig(['queue-redis.block_for' => -1])->blockFor();
    })->throws(RedisQueueException::class, 'queue-redis.block_for');
});
