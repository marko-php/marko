<?php

declare(strict_types=1);

use Amp\CancelledException;

use function Amp\delay;
use function Amp\Socket\connect;

use Amp\Socket\Socket;
use Amp\TimeoutCancellation;
use Marko\Broadcasting\Amphp\AmphpBroadcastingConfig;
use Marko\Broadcasting\Amphp\Auth\AmphpSignature;
use Marko\Broadcasting\Amphp\Driver\AmphpBroadcaster;
use Marko\Broadcasting\Amphp\Server\AmphpSseServer;
use Marko\Broadcasting\Amphp\Tests\Support\InMemoryPubSub;
use Marko\Broadcasting\Amphp\Tests\Support\SseTestClient;
use Marko\Clock\SystemClock;
use Marko\Testing\Fake\FakeLogger;
use Revolt\EventLoop;
use Revolt\EventLoop\Driver\StreamSelectDriver;

class LimitedSseServer extends AmphpSseServer
{
    public function __construct(
        AmphpBroadcastingConfig $amphpBroadcastingConfig,
        InMemoryPubSub $subscriber,
        AmphpSignature $amphpSignature,
        FakeLogger $logger,
        SystemClock $clock,
        private readonly ?int $socketLimitOverride = null,
        private readonly ?int $idleTimeoutOverride = null,
    ) {
        parent::__construct($amphpBroadcastingConfig, $subscriber, $amphpSignature, $logger, $clock);
    }

    public function limits(): array
    {
        return [
            'streams' => $this->maxConnections(),
            'sockets' => $this->socketLimit(),
            'perIp' => $this->perIpSocketLimit(),
        ];
    }

    protected function socketLimit(): int
    {
        return $this->socketLimitOverride ?? parent::socketLimit();
    }

    protected function idleConnectionTimeout(): int
    {
        return $this->idleTimeoutOverride ?? parent::idleConnectionTimeout();
    }
}

/**
 * @param array<string, mixed> $overrides AmphpBroadcastingConfig constructor arguments
 * @return array{server: LimitedSseServer, broadcaster: AmphpBroadcaster, port: int}
 */
function startLimitedSseServer(
    array $overrides = [],
    ?int $socketLimit = null,
    ?int $idleTimeout = null,
): array {
    $config = new AmphpBroadcastingConfig(...[
        'host' => '127.0.0.1',
        'port' => 0,
        'channelPrefix' => 'b.',
        'appKey' => 'app-secret',
        'heartbeat' => 30,
        'logInterval' => 0,
        ...$overrides,
    ]);
    $pubSub = new InMemoryPubSub();
    $clock = new SystemClock();
    $server = new LimitedSseServer(
        $config,
        $pubSub,
        new AmphpSignature($config, $clock),
        new FakeLogger(),
        $clock,
        $socketLimit,
        $idleTimeout,
    );
    $server->start();

    return [
        'server' => $server,
        'broadcaster' => new AmphpBroadcaster($pubSub, $config, $clock),
        'port' => (int) $server->port(),
    ];
}

/**
 * Open a TCP connection that never sends a byte.
 */
function idleConnection(
    int $port,
): Socket {
    return connect("tcp://127.0.0.1:$port");
}

/**
 * Send a health request on a connection and wait up to $timeout seconds for the response.
 * Returns null when the server sends nothing.
 */
function healthResponse(
    Socket $socket,
    float $timeout = 5.0,
): ?string {
    $socket->write("GET /health HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");

    try {
        return $socket->read(new TimeoutCancellation($timeout));
    } catch (CancelledException) {
        return null;
    }
}

afterEach(function (): void {
    if (isset($this->sse)) {
        $this->sse['server']->stop(1.0);
    }
});

describe('AmphpSseServer connection limits', function (): void {
    it('stops accepting TCP connections once the socket limit is reached', function (): void {
        $this->sse = startLimitedSseServer(socketLimit: 3);
        $idle = [];

        for ($i = 0; $i < 3; $i++) {
            $idle[] = idleConnection($this->sse['port']);
        }

        $extra = idleConnection($this->sse['port']);

        expect(healthResponse($extra, 0.5))->toBeNull();
    });

    it('keeps serving open streams while idle connections fill the socket limit', function (): void {
        $this->sse = startLimitedSseServer(['maxConnections' => 2]);
        $first = SseTestClient::get($this->sse['port'], '/stream?channels=shows.42');
        $second = SseTestClient::get($this->sse['port'], '/stream?channels=shows.42');
        $first->waitFor(":ok\n\n");
        $second->waitFor(":ok\n\n");
        $idle = [];

        for ($i = 0; $i < AmphpSseServer::SOCKET_HEADROOM + 1; $i++) {
            $idle[] = idleConnection($this->sse['port']);
        }

        $this->sse['broadcaster']->broadcast('shows.42', 'seat.sold', [], 'evt-1');

        expect($first->waitFor('id: evt-1'))->toContain('id: evt-1')
            ->and($second->waitFor('id: evt-1'))->toContain('id: evt-1');
    });

    it('accepts a new connection after an idle connection is closed', function (): void {
        $this->sse = startLimitedSseServer(socketLimit: 2);
        $first = idleConnection($this->sse['port']);
        $second = idleConnection($this->sse['port']);
        $third = idleConnection($this->sse['port']);
        $first->close();

        expect(healthResponse($third))->toContain('200 OK');
    });

    it('closes a connection that sends no request within the idle timeout', function (): void {
        $this->sse = startLimitedSseServer(idleTimeout: 1);
        $idle = idleConnection($this->sse['port']);

        expect($idle->read(new TimeoutCancellation(5.0)))->toBeNull();
    });

    it(
        'keeps the socket limit at or below the stream_select limit when the loop uses stream_select',
        function (): void {
            if (!EventLoop::getDriver() instanceof StreamSelectDriver) {
                $this->markTestSkipped(
                    'An ev/uv/event loop driver is installed, so stream_select() limits do not apply.',
                );
            }

            $this->sse = startLimitedSseServer(['maxConnections' => 5000]);
            $limits = $this->sse['server']->limits();

            expect($limits['sockets'])->toBeLessThanOrEqual(AmphpSseServer::STREAM_SELECT_LIMIT)
                ->and($limits['streams'])->toBeLessThanOrEqual($limits['sockets'] - AmphpSseServer::SOCKET_HEADROOM);
        },
    );

    it('applies a per-IP socket limit when no trusted proxies are configured', function (): void {
        $this->sse = startLimitedSseServer(['maxConnectionsPerIp' => 5]);

        expect($this->sse['server']->limits()['perIp'])->toBe(5 + AmphpSseServer::SOCKET_HEADROOM);
    });

    it('applies no per-IP socket limit when trusted proxies are configured', function (): void {
        $this->sse = startLimitedSseServer(['maxConnectionsPerIp' => 5, 'trustedProxies' => ['127.0.0.1']]);

        expect($this->sse['server']->limits()['perIp'])->toBeNull();
    });

    it('applies no per-IP socket limit when max_connections_per_ip is zero', function (): void {
        $this->sse = startLimitedSseServer(['maxConnectionsPerIp' => 0]);

        expect($this->sse['server']->limits()['perIp'])->toBeNull();
    });

    it('closes a keep-alive connection that stays idle after a non-stream response', function (): void {
        $this->sse = startLimitedSseServer(idleTimeout: 1);
        $socket = idleConnection($this->sse['port']);
        $socket->write("GET /health HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n");
        $cancellation = new TimeoutCancellation(5.0);
        $received = '';

        while (($chunk = $socket->read($cancellation)) !== null) {
            $received .= $chunk;
        }

        expect($received)->toContain('200 OK');
    });

    it('keeps an open stream past the idle timeout', function (): void {
        $this->sse = startLimitedSseServer(idleTimeout: 1);
        $client = SseTestClient::get($this->sse['port'], '/stream?channels=shows.42');
        $client->waitFor(":ok\n\n");
        delay(2.5);

        $this->sse['broadcaster']->broadcast('shows.42', 'seat.sold', [], 'evt-late');

        expect($client->waitFor('id: evt-late'))->toContain('id: evt-late');
    });
});
