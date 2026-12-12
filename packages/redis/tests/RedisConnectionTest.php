<?php

declare(strict_types=1);

namespace Marko\Redis\Tests;

use Marko\Core\Support\ErrorCapture;
use Marko\Redis\Exceptions\RedisConnectionException;
use Marko\Redis\RedisConnection;
use Marko\Redis\RedisConnectionInterface;
use Predis\Client;
use Predis\ClientInterface;
use Predis\Connection\ConnectionException;
use Predis\Connection\Parameters;
use Predis\Connection\Resource\Stream;
use Predis\Connection\StreamConnection;
use Predis\PredisException;
use SensitiveParameter;

class ScriptedStreamConnection extends StreamConnection
{
    public static string $replies = '';

    /** @var resource */
    private $server;

    protected function createResource(): Stream
    {
        [$client, $this->server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        fwrite($this->server, self::$replies);

        return new Stream($client);
    }
}

/**
 * A RedisConnection whose Predis client runs the real handshake against replies written in advance.
 */
function createScriptedRedisConnection(
    string $replies,
    ?string $password,
): RedisConnection {
    ScriptedStreamConnection::$replies = $replies;

    return new class ($password) extends RedisConnection
    {
        public function __construct(
            #[SensitiveParameter] ?string $password,
        ) {
            parent::__construct(host: '127.0.0.1', port: 6379, password: $password, database: 3, scheme: 'tcp');
        }

        protected function createClient(): ClientInterface
        {
            $client = new Client(
                $this->connectionParameters(),
                ['connections' => ['tcp' => ScriptedStreamConnection::class]],
            );
            $this->connect($client);

            return $client;
        }
    };
}

function createMockRedisClient(): ClientInterface
{
    /** @noinspection PhpMissingParentConstructorInspection - Test stub intentionally skips parent */
    return new class () extends Client
    {
        /** @noinspection PhpMissingParentConstructorInspection */
        public function __construct() {}
    };
}

function createTestableRedisConnection(
    ?ClientInterface $mockClient = null,
): RedisConnection {
    $mockClient ??= createMockRedisClient();

    return new class ($mockClient) extends RedisConnection
    {
        public function __construct(
            private readonly ClientInterface $mockClient,
        ) {
            parent::__construct(host: '127.0.0.1', port: 6379, password: null, database: 0, scheme: 'tcp');
        }

        protected function createClient(): ClientInterface
        {
            return $this->mockClient;
        }
    };
}

describe('RedisConnection', function (): void {
    it('implements RedisConnectionInterface', function (): void {
        expect(createTestableRedisConnection())->toBeInstanceOf(RedisConnectionInterface::class);
    });

    it(
        'throws RedisConnectionException naming host, port and config file when the connection is refused',
        function (): void {
            $connection = new class () extends RedisConnection
            {
                public function __construct()
                {
                    parent::__construct(
                        host: 'redis.internal',
                        port: 6390,
                        password: null,
                        database: 0,
                        scheme: 'tcp',
                    );
                }

                protected function createClient(): ClientInterface
                {
                    /** @noinspection PhpMissingParentConstructorInspection - Test stub intentionally skips parent */
                    $client = new class () extends Client
                    {
                        /** @noinspection PhpMissingParentConstructorInspection */
                        public function __construct() {}

                        public function connect(): void
                        {
                            throw new ConnectionException(
                                new StreamConnection(new Parameters()),
                                'Connection refused [tcp://redis.internal:6390]',
                            );
                        }
                    };

                    $this->connect($client);

                    return $client;
                }
            };

            try {
                $connection->client();
                $this->fail('Expected RedisConnectionException');
            } catch (RedisConnectionException $e) {
                expect($e->getMessage())->toContain('redis.internal:6390')
                    ->and($e->getSuggestion())->toContain('config/redis.php')
                    ->and($e->getSuggestion())->toContain('REDIS_HOST')
                    ->and($e->getPrevious())->not->toBeNull()
                    ->and($connection->isConnected())->toBeFalse();
            }
        },
    );

    it('throws RedisConnectionException when nothing listens on the port', function (): void {
        $connection = new RedisConnection(
            host: '127.0.0.1',
            port: 1,
            password: 'hunter2-secret',
            database: 0,
            scheme: 'tcp',
        );
        $failure = null;

        try {
            ErrorCapture::run($warning, fn (): mixed => $connection->client());
        } catch (RedisConnectionException $e) {
            $failure = $e;
        }

        expect($failure)->toBeInstanceOf(RedisConnectionException::class)
            ->and($failure->getMessage())->toContain('127.0.0.1:1')
            ->and($failure->getMessage())->not->toContain('hunter2-secret')
            ->and($failure->getPrevious())->toBeInstanceOf(PredisException::class)
            ->and($connection->isConnected())->toBeFalse();
    });

    it('throws RedisConnectionException with the server reason when the login fails', function (): void {
        $connection = createScriptedRedisConnection(
            "-WRONGPASS invalid username-password pair or user is disabled.\r\n"
            . "-NOAUTH Authentication required.\r\n"
            . "-NOAUTH Authentication required.\r\n"
            . "-NOAUTH Authentication required.\r\n"
            . "-WRONGPASS invalid username-password pair or user is disabled.\r\n",
            'hunter2-secret',
        );

        try {
            $connection->client();
            $this->fail('Expected RedisConnectionException');
        } catch (RedisConnectionException $e) {
            expect($e->getMessage())->toContain('127.0.0.1:6379')
                ->and($e->getMessage())->toContain('WRONGPASS')
                ->and($e->getMessage())->not->toContain('hunter2-secret')
                ->and($connection->isConnected())->toBeFalse();
        }
    });

    it(
        'throws RedisConnectionException with the server reason when the database cannot be selected',
        function (): void {
            $connection = createScriptedRedisConnection(
                "*0\r\n+OK\r\n+OK\r\n-ERR DB index is out of range\r\n",
                null,
            );

            try {
                $connection->client();
                $this->fail('Expected RedisConnectionException');
            } catch (RedisConnectionException $e) {
                expect($e->getMessage())->toContain('127.0.0.1:6379')
                    ->and($e->getMessage())->toContain('DB index is out of range')
                    ->and($connection->isConnected())->toBeFalse();
            }
        },
    );

    it('exposes the host, port, password, database and scheme it was created with', function (): void {
        $connection = new RedisConnection(
            host: 'redis.example.com',
            port: 6380,
            password: 'secret',
            database: 2,
            scheme: 'tcp',
        );

        expect($connection->host)->toBe('redis.example.com')
            ->and($connection->port)->toBe(6380)
            ->and($connection->password)->toBe('secret')
            ->and($connection->database)->toBe(2)
            ->and($connection->scheme)->toBe('tcp');
    });

    it('builds plain tcp parameters without TLS context options', function (): void {
        $connection = new RedisConnection(host: '127.0.0.1', port: 6379, password: null, database: 1, scheme: 'tcp');

        expect($connection->connectionParameters())->toBe([
            'scheme' => 'tcp',
            'host' => '127.0.0.1',
            'port' => 6379,
            'database' => 1,
        ]);
    });

    it('omits the password from the parameters when it is null', function (): void {
        $connection = new RedisConnection(host: '127.0.0.1', port: 6379, password: null, database: 0, scheme: 'tcp');

        expect($connection->connectionParameters())->not->toHaveKey('password');
    });

    it('builds TLS connection parameters that verify the server certificate and host name', function (): void {
        $connection = new RedisConnection(
            host: 'cache.example.com',
            port: 6380,
            password: 'secret',
            database: 0,
            scheme: 'tls',
        );

        expect($connection->connectionParameters())->toBe([
            'scheme' => 'tls',
            'host' => 'cache.example.com',
            'port' => 6380,
            'database' => 0,
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'peer_name' => 'cache.example.com',
            ],
            'password' => 'secret',
        ]);
    });

    it('throws RedisConnectionException for an unknown scheme', function (): void {
        expect(fn () => new RedisConnection(
            host: '127.0.0.1',
            port: 6379,
            password: null,
            database: 0,
            scheme: 'rediss',
        ))->toThrow(RedisConnectionException::class, "Invalid Redis connection scheme 'rediss'");
    });

    it('lazily connects on first client call', function (): void {
        $connection = createTestableRedisConnection();

        expect($connection->isConnected())->toBeFalse();

        $client = $connection->client();

        expect($connection->isConnected())->toBeTrue()
            ->and($client)->toBeInstanceOf(ClientInterface::class);
    });

    it('returns same client on subsequent calls', function (): void {
        $connection = createTestableRedisConnection();

        expect($connection->client())->toBe($connection->client());
    });

    it('disconnects and clears client reference', function (): void {
        $connection = createTestableRedisConnection();

        $connection->client();
        $connection->disconnect();

        expect($connection->isConnected())->toBeFalse();
    });

    it('reconnects after disconnect', function (): void {
        $connection = createTestableRedisConnection();

        $connection->client();
        $connection->disconnect();
        $connection->client();

        expect($connection->isConnected())->toBeTrue();
    });
});
