<?php

declare(strict_types=1);

namespace Marko\Queue\Rabbitmq\Tests;

use Marko\Queue\Rabbitmq\Exceptions\RabbitmqException;
use Marko\Queue\Rabbitmq\RabbitmqConnection;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AbstractConnection;
use PhpAmqpLib\Exception\AMQPIOException;

function createMockAmqpConnection(): AbstractConnection
{
    /** @noinspection PhpMissingParentConstructorInspection - Test stub intentionally skips parent */
    $mockChannel = new class () extends AMQPChannel
    {
        /** @noinspection PhpMissingParentConstructorInspection */
        public function __construct() {}
    };

    /** @noinspection PhpMissingParentConstructorInspection - Test stub intentionally skips parent */
    return new class ($mockChannel) extends AbstractConnection
    {
        /** @noinspection PhpMissingParentConstructorInspection */
        public function __construct(
            private readonly AMQPChannel $mockChannel,
        ) {}

        public function channel(
            $channel_id = null,
        ): AMQPChannel {
            return $this->mockChannel;
        }

        public function isConnected(): bool
        {
            return true;
        }
    };
}

it('throws RabbitmqException naming host, port and config file when the connection is refused', function (): void {
    $connection = new class () extends RabbitmqConnection
    {
        public function __construct()
        {
            parent::__construct(host: 'rabbit.internal', port: 5671, user: 'app', password: 'secret');
        }

        protected function createConnection(): AbstractConnection
        {
            throw new AMQPIOException('stream_socket_client(): Unable to connect (Connection refused)', 111);
        }
    };

    try {
        $connection->channel();
        $this->fail('Expected RabbitmqException');
    } catch (RabbitmqException $e) {
        expect($e->getMessage())->toContain('rabbit.internal:5671')
            ->and($e->getSuggestion())->toContain('config/queue-rabbitmq.php')
            ->and($e->getSuggestion())->toContain('RABBITMQ_HOST')
            ->and($e->getPrevious())->toBeInstanceOf(AMQPIOException::class)
            ->and($connection->isConnected())->toBeFalse();
    }
});

function createTestableConnection(
    ?AbstractConnection $mockAmqpConnection = null,
): RabbitmqConnection {
    $mockAmqpConnection ??= createMockAmqpConnection();

    return new class ($mockAmqpConnection) extends RabbitmqConnection
    {
        public function __construct(
            private readonly AbstractConnection $mockConnection,
        ) {
            parent::__construct();
        }

        protected function createConnection(): AbstractConnection
        {
            return $this->mockConnection;
        }
    };
}

describe('RabbitmqConnection', function (): void {
    it('creates RabbitmqConnection with default configuration', function (): void {
        $connection = new RabbitmqConnection();

        expect($connection)
            ->toBeInstanceOf(RabbitmqConnection::class)
            ->and($connection->host)->toBe('localhost')
            ->and($connection->port)->toBe(5672)
            ->and($connection->user)->toBe('guest')
            ->and($connection->password)->toBe('guest')
            ->and($connection->vhost)->toBe('/');
    });

    it('creates RabbitmqConnection with custom host port user and vhost', function (): void {
        $connection = new RabbitmqConnection(
            host: 'rabbitmq.example.com',
            port: 5673,
            user: 'admin',
            password: 'secret',
            vhost: '/production',
        );

        expect($connection->host)->toBe('rabbitmq.example.com')
            ->and($connection->port)->toBe(5673)
            ->and($connection->user)->toBe('admin')
            ->and($connection->password)->toBe('secret')
            ->and($connection->vhost)->toBe('/production');
    });

    it('refuses the default guest/guest credentials for a non-loopback host', function (string $host): void {
        expect(fn (): RabbitmqConnection => new RabbitmqConnection(host: $host))
            ->toThrow(RabbitmqException::class, "Refusing to connect to RabbitMQ at '$host'");
    })->with(['rabbitmq.example.com', 'rabbitmq', '10.0.0.5', '2001:db8::1', '127.example.com']);

    it('suggests a dedicated user when refusing guest/guest', function (): void {
        try {
            new RabbitmqConnection(host: 'rabbitmq.example.com', user: 'guest', password: 'guest');
            $this->fail('Expected RabbitmqException');
        } catch (RabbitmqException $e) {
            expect($e->getSuggestion())->toContain('RABBITMQ_USER')
                ->and($e->getSuggestion())->toContain('RABBITMQ_PASSWORD');
        }
    });

    it('allows the default guest/guest credentials for a loopback host', function (string $host): void {
        $connection = new RabbitmqConnection(host: $host);

        expect($connection->host)->toBe($host)
            ->and($connection->user)->toBe('guest');
    })->with(['localhost', 'LOCALHOST', '127.0.0.1', '127.1.2.3', '::1', '[::1]', '0:0:0:0:0:0:0:1']);

    it('allows guest with a non-default password on a non-loopback host', function (): void {
        $connection = new RabbitmqConnection(host: 'rabbitmq.example.com', user: 'guest', password: 'rotated');

        expect($connection->host)->toBe('rabbitmq.example.com');
    });

    it('lazily connects on first channel call', function (): void {
        $connection = createTestableConnection();

        // Before calling channel(), should not be connected
        expect($connection->isConnected())->toBeFalse();

        // Call channel() - this should trigger lazy connection
        $channel = $connection->channel();

        expect($connection->isConnected())->toBeTrue()
            ->and($channel)->toBeInstanceOf(AMQPChannel::class);
    });

    it('returns same channel on subsequent calls', function (): void {
        $connection = createTestableConnection();

        $channel1 = $connection->channel();
        $channel2 = $connection->channel();

        expect($channel1)->toBe($channel2);
    });

    it('reports connected status correctly', function (): void {
        $connection = createTestableConnection();

        // Before connecting, should report not connected
        expect($connection->isConnected())->toBeFalse();

        // After channel() call (which triggers connection), should report connected
        $connection->channel();

        expect($connection->isConnected())->toBeTrue();
    });

    it('disconnects and clears channel reference', function (): void {
        $connection = createTestableConnection();

        // Connect by requesting a channel
        $connection->channel();
        expect($connection->isConnected())->toBeTrue();

        // Disconnect
        $connection->disconnect();

        expect($connection->isConnected())->toBeFalse();

        // After disconnect, calling channel() again should reconnect
        $connection->channel();

        expect($connection->isConnected())->toBeTrue();
    });

    it('creates SSL connection when TLS options are provided', function (): void {
        $capturedContext = null;

        $mockAmqpConnection = createMockAmqpConnection();

        $tlsOptions = [
            'cafile' => '/path/to/ca.pem',
            'local_cert' => '/path/to/cert.pem',
            'local_pk' => '/path/to/key.pem',
            'verify_peer' => true,
        ];

        $connection = new class ($tlsOptions, $capturedContext, $mockAmqpConnection) extends RabbitmqConnection
        {
            public function __construct(
                array $tlsOptions,
                /** @noinspection PhpPropertyOnlyWrittenInspection - Reference property modifies external variable */
                private mixed &$capturedContext,
                private readonly AbstractConnection $mockConnection,
            ) {
                parent::__construct(
                    port: 5671,
                    tlsOptions: $tlsOptions,
                );
            }

            protected function createConnection(): AbstractConnection
            {
                // Call parent to verify it builds the context, but capture the context
                // We can't actually connect, so we intercept and return our mock
                $this->capturedContext = $this->buildSslContext();

                return $this->mockConnection;
            }
        };

        // Trigger connection
        $connection->channel();

        // Verify SSL context was created
        expect($capturedContext)->not->toBeNull()
            ->and(is_resource($capturedContext)
            || is_object($capturedContext))->toBeTrue();

        // Verify stream context options contain SSL settings
        $options = stream_context_get_options($capturedContext);
        expect($options)->toHaveKey('ssl')
            ->and($options['ssl'])->toHaveKey('cafile')
            ->and($options['ssl']['cafile'])->toBe('/path/to/ca.pem')
            ->and($options['ssl'])->toHaveKey('verify_peer')
            ->and($options['ssl']['verify_peer'])->toBeTrue();
    });

    it(
        'builds a TLS context with verification defaults for any non-null tls config, keeping explicitly configured options',
        function (array $tlsOptions, array $expected): void {
            $connection = new class ($tlsOptions) extends RabbitmqConnection
            {
                public function __construct(
                    array $tlsOptions,
                ) {
                    parent::__construct(
                        port: 5671,
                        tlsOptions: $tlsOptions,
                    );
                }

                /**
                 * @return resource|null
                 */
                public function exposeSslContext()
                {
                    return $this->buildSslContext();
                }
            };

            $context = $connection->exposeSslContext();

            expect($context)->not->toBeNull();

            $options = stream_context_get_options($context);

            expect($options)->toHaveKey('ssl')
                ->and($options['ssl'])->toBe($expected);
        },
    )->with([
        'empty tls config' => [
            [],
            [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'crypto_method' => STREAM_CRYPTO_METHOD_TLS_CLIENT,
            ],
        ],
        'partial tls config' => [
            [
                'cafile' => '/path/ca.pem',
                'verify_peer' => false,
                'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT,
            ],
            [
                'cafile' => '/path/ca.pem',
                'verify_peer' => false,
                'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT,
                'verify_peer_name' => true,
            ],
        ],
    ]);
});
