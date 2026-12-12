<?php

declare(strict_types=1);

use Marko\Cache\Redis\Config\RedisCacheConfig;
use Marko\Cache\Redis\Lock\RedisLockStore;
use Marko\Redis\RedisConnectionFactoryInterface;
use Marko\Redis\RedisConnectionInterface;
use Marko\Testing\Fake\FakeConfigRepository;
use Predis\Client;
use Predis\ClientInterface;
use Time\Duration;

/** @noinspection PhpMissingParentConstructorInspection - Test stub intentionally skips parent */
class RecordingLockClient extends Client
{
    /** @var list<list<mixed>> */
    public array $setCalls = [];

    /** @noinspection PhpMissingParentConstructorInspection */
    public function __construct() {}

    public function set(
        $key,
        $value,
        ...$args,
    ): mixed {
        $this->setCalls[] = [$key, $value, ...$args];

        return 'OK';
    }
}

function createRecordingLockStore(
    RecordingLockClient $client,
): RedisLockStore {
    $connection = new readonly class ($client) implements RedisConnectionInterface
    {
        public function __construct(
            private ClientInterface $client,
        ) {}

        public function client(): ClientInterface
        {
            return $this->client;
        }

        public function disconnect(): void {}

        public function isConnected(): bool
        {
            return true;
        }
    };
    $factory = new readonly class ($connection) implements RedisConnectionFactoryInterface
    {
        public function __construct(
            private RedisConnectionInterface $connection,
        ) {}

        public function connection(
            string $name,
        ): RedisConnectionInterface {
            return $this->connection;
        }
    };

    return new RedisLockStore(
        $factory,
        new RedisCacheConfig(new FakeConfigRepository([
            'cache-redis.connection' => 'default',
            'cache-redis.prefix' => 'marko:cache:',
        ])),
    );
}

describe('RedisLockStore', function (): void {
    it('sends the lock expiry to Redis in milliseconds', function (): void {
        $client = new RecordingLockClient();
        $store = createRecordingLockStore($client);

        $store->acquire('video:42', 'owner-a', Duration::fromSeconds(30));
        $store->acquire('video:43', 'owner-a', Duration::fromMilliseconds(1500));
        $store->acquire('video:44', 'owner-a', Duration::fromNanoseconds(1));

        expect($client->setCalls)->toBe([
            ['marko:cache:lock:video:42', 'owner-a', 'PX', 30000, 'NX'],
            ['marko:cache:lock:video:43', 'owner-a', 'PX', 1500, 'NX'],
            ['marko:cache:lock:video:44', 'owner-a', 'PX', 1, 'NX'],
        ]);
    });
});
