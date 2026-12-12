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
use Marko\Broadcasting\Amphp\Tests\Support\StreamSelectServerProbe;
use Marko\Clock\SystemClock;
use Marko\Log\LogLevel;
use Marko\Testing\Fake\FakeLogger;
use Revolt\EventLoop\Driver\StreamSelectDriver;
use Time\Duration;

class LimitedSseServer extends AmphpSseServer
{
    public function __construct(
        AmphpBroadcastingConfig $amphpBroadcastingConfig,
        InMemoryPubSub $subscriber,
        AmphpSignature $amphpSignature,
        FakeLogger $logger,
        SystemClock $clock,
        private readonly ?int $socketLimitOverride = null,
        private readonly int|false|null $openFileLimitOverride = false,
    ) {
        parent::__construct($amphpBroadcastingConfig, $subscriber, $amphpSignature, $logger, $clock);
    }

    /**
     * @return array{streams: int, sockets: int, perIp: ?int, openFiles: ?int}
     */
    public function limits(): array
    {
        return [
            'streams' => $this->maxConnections(),
            'sockets' => $this->socketLimit(),
            'perIp' => $this->perIpSocketLimit(),
            'openFiles' => $this->openFileLimit(),
        ];
    }

    protected function socketLimit(): int
    {
        return $this->socketLimitOverride ?? parent::socketLimit();
    }

    protected function openFileLimit(): ?int
    {
        return $this->openFileLimitOverride === false
            ? parent::openFileLimit()
            : $this->openFileLimitOverride;
    }
}

/**
 * @param array<string, mixed> $overrides AmphpBroadcastingConfig constructor arguments
 * @param int|false|null $openFileLimit false reads the process limit; null means it cannot be read
 * @return array{server: LimitedSseServer, broadcaster: AmphpBroadcaster, port: int, logger: FakeLogger}
 */
function startLimitedSseServer(
    array $overrides = [],
    ?int $socketLimit = null,
    int|false|null $openFileLimit = false,
): array {
    $config = new AmphpBroadcastingConfig(...[
        'host' => '127.0.0.1',
        'port' => 0,
        'channelPrefix' => 'b.',
        'appKey' => 'app-secret',
        'heartbeat' => Duration::fromSeconds(30),
        'logInterval' => Duration::fromSeconds(0),
        ...$overrides,
    ]);
    $pubSub = new InMemoryPubSub();
    $clock = new SystemClock();
    $logger = new FakeLogger();
    $server = new LimitedSseServer(
        $config,
        $pubSub,
        new AmphpSignature($config, $clock),
        $logger,
        $clock,
        $socketLimit,
        $openFileLimit,
    );
    $server->start();

    return [
        'server' => $server,
        'broadcaster' => new AmphpBroadcaster($pubSub, $config, $clock),
        'port' => (int) $server->port(),
        'logger' => $logger,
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
        $this->sse['server']->stop(Duration::fromSeconds(1));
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

    it('closes a connection that sends no request within the configured idle timeout', function (): void {
        $this->sse = startLimitedSseServer(['idleTimeout' => Duration::fromSeconds(1)]);
        $idle = idleConnection($this->sse['port']);

        expect($idle->read(new TimeoutCancellation(5.0)))->toBeNull();
    });

    it(
        'keeps the socket limit at or below the stream_select limit when REVOLT_DRIVER selects StreamSelectDriver',
        function (): void {
            $probe = StreamSelectServerProbe::run();

            expect($probe['driver'])->toBe(StreamSelectDriver::class)
                ->and($probe['sockets'])->toBeLessThanOrEqual(AmphpSseServer::STREAM_SELECT_LIMIT)
                ->and($probe['streams'])
                ->toBeLessThanOrEqual($probe['sockets'] - AmphpSseServer::SOCKET_HEADROOM);
        },
    );

    it('reads the soft open-file limit of the process', function (): void {
        if (!function_exists('posix_getrlimit')) {
            $this->markTestSkipped('ext-posix is not loaded, so the open-file limit cannot be read.');
        }

        $soft = posix_getrlimit(POSIX_RLIMIT_NOFILE)[0];

        if (!is_int($soft)) {
            $this->markTestSkipped('The soft open-file limit is unlimited.');
        }

        $this->sse = startLimitedSseServer();

        expect($this->sse['server']->limits()['openFiles'])->toBe($soft);
    });

    it(
        'warns about the open-file limit only when the socket limit reaches it',
        function (?int $openFileLimit, bool $warns): void {
            $this->sse = startLimitedSseServer(socketLimit: 1000, openFileLimit: $openFileLimit);
            $warnings = array_filter(
                array_column($this->sse['logger']->entriesForLevel(LogLevel::Warning), 'message'),
                fn (string $message): bool => str_contains($message, 'open-file')
                    || str_contains($message, 'ulimit'),
            );

            expect(array_values($warnings))->toBe(
                $warns
                    ? [sprintf(
                        'max_connections needs %d sockets, but this process may open only %d files (ulimit -n): connections beyond that limit will fail. Raise the open-file limit above %d or lower broadcasting-amphp.max_connections.',
                        1000,
                        $openFileLimit,
                        1000,
                    )]
                    : [],
            );
        },
    )->with([
        'far below the socket limit' => [10, true],
        'equal to the socket limit' => [1000, true],
        'one above the socket limit' => [1001, false],
        'unreadable' => [null, false],
    ]);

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
        $this->sse = startLimitedSseServer(['idleTimeout' => Duration::fromSeconds(1)]);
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
        $this->sse = startLimitedSseServer(['idleTimeout' => Duration::fromSeconds(1)]);
        $client = SseTestClient::get($this->sse['port'], '/stream?channels=shows.42');
        $client->waitFor(":ok\n\n");
        delay(2.5);

        $this->sse['broadcaster']->broadcast('shows.42', 'seat.sold', [], 'evt-late');

        expect($client->waitFor('id: evt-late'))->toContain('id: evt-late');
    });
});
