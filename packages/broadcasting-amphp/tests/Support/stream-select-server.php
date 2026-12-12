<?php

declare(strict_types=1);

/**
 * Child process of StreamSelectServerProbe: starts an SSE server with max_connections far above
 * the stream_select() limit and prints one JSON line with the loop driver, the connection limits
 * and the warnings the server logged. The driver comes from the REVOLT_DRIVER environment variable.
 */

use Marko\Broadcasting\Amphp\AmphpBroadcastingConfig;
use Marko\Broadcasting\Amphp\Auth\AmphpSignature;
use Marko\Broadcasting\Amphp\Server\AmphpSseServer;
use Marko\Broadcasting\Amphp\Tests\Support\InMemoryPubSub;
use Marko\Clock\SystemClock;
use Marko\Log\LogLevel;
use Marko\Testing\Fake\FakeLogger;
use Revolt\EventLoop;
use Time\Duration;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

$config = new AmphpBroadcastingConfig(
    host: '127.0.0.1',
    port: 0,
    channelPrefix: 'b.',
    appKey: 'app-secret',
    heartbeat: Duration::fromSeconds(30),
    maxConnections: 5000,
    logInterval: Duration::fromSeconds(0),
);
$logger = new FakeLogger();
$clock = new SystemClock();
$signature = new AmphpSignature($config, $clock);

$server = new class ($config, new InMemoryPubSub(), $signature, $logger, $clock) extends AmphpSseServer
{
    /**
     * @return array{streams: int, sockets: int}
     */
    public function limits(): array
    {
        return [
            'streams' => $this->maxConnections(),
            'sockets' => $this->socketLimit(),
        ];
    }
};

$server->start();

echo json_encode([
    'driver' => EventLoop::getDriver()::class,
    ...$server->limits(),
    'warnings' => array_column($logger->entriesForLevel(LogLevel::Warning), 'message'),
], JSON_THROW_ON_ERROR), "\n";

$server->stop(Duration::fromSeconds(1));
