<?php

declare(strict_types=1);

namespace Marko\Broadcasting\Amphp\Server;

use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\Driver\ClientFactory;
use Amp\Http\Server\Middleware;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler;
use Amp\Http\Server\Response;
use Amp\Socket\Socket;
use Amp\Socket\SocketException;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Revolt\EventLoop;
use Time\Duration;

/**
 * Stops idle connections from holding sockets, in two ways:
 *
 * 1. Closes connections that never send a request within a short timeout. amphp's HTTP/1 driver
 *    applies its stream timeout to a fresh connection too, and that one has to stay long enough
 *    for idle SSE streams, so a client that connects and says nothing would hold a socket (and a
 *    slot under the socket limit) for that long.
 * 2. Sends `Connection: close` on every response that is not an event stream, so a keep-alive
 *    connection cannot sit idle after a cheap request (health check, rejection).
 *
 * Registered as the client factory (starts the clock) and as a middleware (stops it once the
 * connection has sent a request, and sets the header).
 */
class IdleConnectionGuard implements ClientFactory, Middleware
{
    /**
     * @var array<int, true> Ids of clients that have sent a request
     */
    private array $requested = [];

    public function __construct(
        private readonly ClientFactory $clientFactory,
        private readonly Duration $timeout,
    ) {}

    /**
     * @throws SocketException|InvalidDurationException
     */
    public function createClient(
        Socket $socket,
    ): ?Client {
        $client = $this->clientFactory->createClient($socket);

        if ($client === null) {
            return null;
        }

        $timer = EventLoop::delay(Durations::toFloatSeconds($this->timeout), function () use ($client): void {
            if (!isset($this->requested[$client->getId()])) {
                $client->close();
            }
        });

        $client->onClose(function () use ($client, $timer): void {
            EventLoop::cancel($timer);
            unset($this->requested[$client->getId()]);
        });

        return $client;
    }

    public function handleRequest(
        Request $request,
        RequestHandler $requestHandler,
    ): Response {
        $this->requested[$request->getClient()->getId()] = true;

        $response = $requestHandler->handleRequest($request);

        if (!str_starts_with($response->getHeader('content-type') ?? '', 'text/event-stream')) {
            $response->setHeader('connection', 'close');
        }

        return $response;
    }
}
