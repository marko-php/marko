<?php

declare(strict_types=1);

namespace Marko\Broadcasting\Amphp\Server;

use function Amp\async;

use Amp\Http\Server\DefaultErrorHandler;

use Amp\Http\Server\Driver\ClientFactory;
use Amp\Http\Server\Driver\ConnectionLimitingClientFactory;
use Amp\Http\Server\Driver\ConnectionLimitingServerSocketFactory;
use Amp\Http\Server\Driver\DefaultHttpDriverFactory;
use Amp\Http\Server\Driver\SocketClientFactory;
use Amp\Http\Server\Middleware\ForwardedHeaderType;
use Amp\Http\Server\Middleware\ForwardedMiddleware;

use function Amp\Http\Server\Middleware\stackMiddleware;

use Amp\Http\Server\SocketHttpServer;
use Amp\Socket\InternetAddress;
use Amp\Socket\SocketException;
use Amp\Sync\LocalSemaphore;
use Amp\TimeoutCancellation;
use Marko\Broadcasting\Amphp\AmphpBroadcastingConfig;
use Marko\Broadcasting\Amphp\Auth\AmphpSignature;
use Marko\Broadcasting\Amphp\Exceptions\AmphpBroadcastException;
use Marko\Broadcasting\Amphp\Log\PsrLoggerBridge;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Marko\Log\Contracts\LoggerInterface;
use Marko\PubSub\SubscriberInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface as PsrLogger;
use Revolt\EventLoop;
use Revolt\EventLoop\Driver\StreamSelectDriver;
use Throwable;
use Time\Duration;
use Time\TimeException;

/**
 * The `broadcasting:serve` HTTP server: an amphp/http-server instance that holds every
 * EventSource connection in one process on the Revolt event loop.
 *
 * The server is built without amphp's compression middleware (it buffers response bodies) and
 * without amphp's own connection/concurrency caps; max_connections and max_connections_per_ip are
 * enforced by StreamRequestHandler with a 503 + Retry-After instead. Raw sockets are bounded
 * separately (total, per IP and idle_timeout), so idle connections cannot exhaust file descriptors.
 */
class AmphpSseServer
{
    /**
     * EventSource reconnect delay announced in the shutdown frame and in the frame sent to a stream
     * whose subscriber token has expired, in milliseconds.
     */
    public const int RECONNECT_RETRY_MS = 1000;

    /**
     * stream_select() is limited to FD_SETSIZE (1024) descriptors, minus a few for listeners and pub/sub.
     * On PHP 8.6 Revolt uses stream_select() only on Windows or when REVOLT_DRIVER selects
     * StreamSelectDriver; the poll driver has no such limit.
     */
    public const int STREAM_SELECT_LIMIT = 1000;

    /**
     * How long stop() waits for in-flight writes when no timeout is given.
     */
    public const int DEFAULT_STOP_TIMEOUT_SECONDS = 30;

    /**
     * Floor for the HTTP driver's stream timeout, in seconds.
     */
    private const int MIN_STREAM_TIMEOUT_SECONDS = 60;

    /**
     * Sockets accepted beyond max_connections for requests that are rejected or are health checks.
     */
    public const int SOCKET_HEADROOM = 8;

    private ?SocketHttpServer $httpServer = null;

    private ?ChannelHub $channelHub = null;

    /**
     * @var list<string>
     */
    private array $timers = [];

    public function __construct(
        private readonly AmphpBroadcastingConfig $amphpBroadcastingConfig,
        private readonly SubscriberInterface $subscriber,
        private readonly AmphpSignature $amphpSignature,
        private readonly LoggerInterface $logger,
        private readonly ClockInterface $clock,
    ) {}

    /**
     * Bind and start serving. Pass port 0 to bind a random free port (see port()).
     *
     * @throws AmphpBroadcastException|InvalidDurationException|TimeException
     */
    public function start(
        ?string $host = null,
        ?int $port = null,
    ): void {
        $config = $this->amphpBroadcastingConfig;
        $address = ($host ?? $config->host) . ':' . ($port ?? $config->port);
        $psrLogger = new PsrLoggerBridge($this->logger);

        $this->channelHub = new ChannelHub(
            $this->subscriber,
            new ReplayBuffer($config->replayBuffer, $config->replayTtl, $this->clock),
            $config,
            $this->logger,
            $this->clock,
        );

        $maxConnections = $this->maxConnections();
        $requestHandler = new StreamRequestHandler(
            $config,
            $this->channelHub,
            $this->amphpSignature,
            $this->logger,
            $maxConnections,
        );

        $httpServer = new SocketHttpServer(
            $psrLogger,
            new ConnectionLimitingServerSocketFactory(new LocalSemaphore($this->socketLimit())),
            $idleConnectionGuard = new IdleConnectionGuard(
                $this->clientFactory($psrLogger),
                $this->idleConnectionTimeout(),
            ),
            [],
            ['GET', 'HEAD', 'OPTIONS'],
            new DefaultHttpDriverFactory($psrLogger, Durations::toSeconds($this->streamTimeout())),
        );

        try {
            $httpServer->expose($address);
        } catch (SocketException $e) {
            throw AmphpBroadcastException::serverStartFailed(
                address: $address,
                reason: $e->getMessage(),
                previous: $e,
            );
        }

        $channelHub = $this->channelHub;
        $httpServer->onStop(static function () use ($channelHub): void {
            $channelHub->closeAll(SseFrame::reconnect(self::RECONNECT_RETRY_MS));
        });

        try {
            $httpServer->start(
                $config->trustedProxies === []
                    ? stackMiddleware($requestHandler, $idleConnectionGuard)
                    : stackMiddleware(
                        $requestHandler,
                        $idleConnectionGuard,
                        new ForwardedMiddleware(ForwardedHeaderType::XForwardedFor, $config->trustedProxies),
                    ),
                new DefaultErrorHandler(),
            );
        } catch (Throwable $e) {
            throw AmphpBroadcastException::serverStartFailed(
                address: $address,
                reason: $e->getMessage(),
                previous: $e,
            );
        }

        $this->httpServer = $httpServer;
        $this->timers[] = EventLoop::repeat(
            Durations::toFloatSeconds($config->heartbeat),
            $channelHub->heartbeat(...),
        );

        if ($config->logInterval > Duration::fromSeconds(0)) {
            $this->timers[] = EventLoop::repeat(Durations::toFloatSeconds($config->logInterval), $this->logStats(...));
        }

        if ($maxConnections < $config->maxConnections) {
            $this->logger->warning(sprintf(
                'The event loop is using stream_select(), which cannot watch more than 1024 sockets: capping max_connections from %d to %d. Unset REVOLT_DRIVER if it is set; otherwise install ext-uv, ext-ev or ext-event for more connections.',
                $config->maxConnections,
                $maxConnections,
            ));
        }

        $socketLimit = $this->socketLimit();
        $openFileLimit = $this->openFileLimit();

        if (
            $openFileLimit !== null
            && $socketLimit >= $openFileLimit
        ) {
            $this->logger->warning(sprintf(
                'max_connections needs %d sockets, but this process may open only %d files (ulimit -n): connections beyond that limit will fail. Raise the open-file limit above %d or lower broadcasting-amphp.max_connections.',
                $socketLimit,
                $openFileLimit,
                $socketLimit,
            ));
        }

        if ($config->appKey === '') {
            $this->logger->warning(
                'broadcasting-amphp.app_key is empty: requests for private channels will be refused with 403',
            );
        }
    }

    /**
     * Stop accepting connections, send every stream a reconnect frame, close the streams and
     * cancel all pub/sub subscriptions. Gives in-flight writes up to $timeout (30 seconds when null).
     *
     * @throws InvalidDurationException When the timeout is negative
     */
    public function stop(
        ?Duration $timeout = null,
    ): void {
        $timeoutSeconds = Durations::toFloatSeconds(
            $timeout ?? Duration::fromSeconds(self::DEFAULT_STOP_TIMEOUT_SECONDS),
        );

        foreach ($this->timers as $timer) {
            EventLoop::cancel($timer);
        }

        $this->timers = [];
        $httpServer = $this->httpServer;
        $this->httpServer = null;

        if ($httpServer === null) {
            return;
        }

        try {
            async($httpServer->stop(...))->await(new TimeoutCancellation($timeoutSeconds));
        } catch (Throwable $e) {
            $this->logger->warning('Broadcasting server did not stop cleanly within the shutdown timeout', [
                'exception' => $e,
            ]);
        }

        $this->channelHub?->closeAll();
    }

    public function isRunning(): bool
    {
        return $this->httpServer !== null;
    }

    /**
     * The port actually bound (useful after starting on port 0).
     */
    public function port(): ?int
    {
        $address = $this->httpServer?->getServers()[0]?->getAddress();

        return $address instanceof InternetAddress ? $address->getPort() : null;
    }

    /**
     * The bound address, e.g. 0.0.0.0:8085, or an empty string when not running.
     */
    public function address(): string
    {
        return $this->httpServer?->getServers()[0]?->getAddress()->toString() ?? '';
    }

    public function channelHub(): ?ChannelHub
    {
        return $this->channelHub;
    }

    /**
     * Open streams this process accepts. stream_select() aborts the whole loop past FD_SETSIZE, so
     * when the loop uses it the limit is capped to leave room for the socket headroom below it. On
     * PHP 8.6 that is only on Windows or when REVOLT_DRIVER selects StreamSelectDriver; the poll
     * driver has no such limit.
     */
    protected function maxConnections(): int
    {
        if (EventLoop::getDriver() instanceof StreamSelectDriver) {
            return min(
                $this->amphpBroadcastingConfig->maxConnections,
                self::STREAM_SELECT_LIMIT - self::SOCKET_HEADROOM,
            );
        }

        return $this->amphpBroadcastingConfig->maxConnections;
    }

    /**
     * TCP connections this process accepts, whether or not they have sent a request. Streams are
     * a subset, so the limit leaves room for requests that are rejected or are health checks.
     */
    protected function socketLimit(): int
    {
        return $this->maxConnections() + self::SOCKET_HEADROOM;
    }

    /**
     * Soft limit on files this process may open (ulimit -n), or null when it cannot be read: no
     * ext-posix (Windows) or no limit set.
     */
    protected function openFileLimit(): ?int
    {
        if (!function_exists('posix_getrlimit')) {
            return null;
        }

        $soft = posix_getrlimit(POSIX_RLIMIT_NOFILE)[0] ?? null;

        return is_int($soft) ? $soft : null;
    }

    /**
     * TCP connections accepted per client IP (localhost excluded by amphp), or null for no limit.
     * Behind trusted proxies every socket comes from the proxy, so the limit cannot apply there.
     */
    protected function perIpSocketLimit(): ?int
    {
        if (
            $this->amphpBroadcastingConfig->maxConnectionsPerIp === 0
            || $this->amphpBroadcastingConfig->trustedProxies !== []
        ) {
            return null;
        }

        return $this->amphpBroadcastingConfig->maxConnectionsPerIp + self::SOCKET_HEADROOM;
    }

    protected function clientFactory(
        PsrLogger $psrLogger,
    ): ClientFactory {
        $clientFactory = new SocketClientFactory($psrLogger);
        $perIpSocketLimit = $this->perIpSocketLimit();

        return $perIpSocketLimit === null
            ? $clientFactory
            : new ConnectionLimitingClientFactory($clientFactory, $psrLogger, $perIpSocketLimit);
    }

    /**
     * How long a connection may stay open without sending a request.
     */
    protected function idleConnectionTimeout(): Duration
    {
        return $this->amphpBroadcastingConfig->idleTimeout;
    }

    /**
     * HTTP driver idle timeout. It is only refreshed by body writes, so it must stay well above
     * the heartbeat or idle streams are dropped.
     *
     * @throws TimeException
     */
    protected function streamTimeout(): Duration
    {
        return max(
            Duration::fromSeconds(self::MIN_STREAM_TIMEOUT_SECONDS),
            $this->amphpBroadcastingConfig->heartbeat->multiplyBy(3),
        );
    }

    private function logStats(): void
    {
        $hub = $this->channelHub;

        if ($hub === null) {
            return;
        }

        $this->logger->info(sprintf(
            'Broadcasting server: %d open streams across %d channels',
            $hub->connectionCount(),
            count($hub->channelCounts()),
        ), ['memory' => memory_get_usage(true)]);
    }
}
