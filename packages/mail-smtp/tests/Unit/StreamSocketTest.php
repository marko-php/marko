<?php

declare(strict_types=1);

namespace Marko\Mail\Smtp\Tests\Unit;

use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Mail\Exceptions\TransportException;
use Marko\Mail\Smtp\SocketInterface;
use Marko\Mail\Smtp\StreamSocket;
use Time\Duration;

/**
 * Test helper: StreamSocket with an injectable stream for unit testing read/write.
 */
class TestableStreamSocket extends StreamSocket
{
    /** @param resource $stream */
    public function injectStream(
        mixed $stream,
    ): void {
        $this->stream = $stream;
    }

    public function applyTimeoutToStream(
        Duration $timeout,
    ): void {
        $this->applyReadTimeout($timeout);
    }

    public function appliedTimeout(): ?Duration
    {
        return $this->timeout;
    }
}

it('implements SocketInterface and reports not connected before connect', function (): void {
    $socket = new StreamSocket();

    expect($socket)->toBeInstanceOf(SocketInterface::class)
        ->and($socket->connected)->toBeFalse();
});

it('reads a single CRLF-terminated reply line from the stream', function (): void {
    $socket = new TestableStreamSocket();
    $mem = fopen('php://memory', 'r+');
    fwrite($mem, "220 smtp.example.com ESMTP ready\r\n");
    rewind($mem);
    $socket->injectStream($mem);

    $result = $socket->read();

    expect($result)->toBe('220 smtp.example.com ESMTP ready');
});

it('accumulates a multi-line SMTP reply (250- continuations) into one read result', function (): void {
    $socket = new TestableStreamSocket();
    $mem = fopen('php://memory', 'r+');
    fwrite($mem, "250-smtp.example.com\r\n250-SIZE 52428800\r\n250-STARTTLS\r\n250 AUTH LOGIN PLAIN\r\n");
    rewind($mem);
    $socket->injectStream($mem);

    $result = $socket->read();

    expect($result)->toContain('250-smtp.example.com')
        ->and($result)->toContain('SIZE 52428800')
        ->and($result)->toContain('STARTTLS')
        ->and($result)->toContain('AUTH LOGIN PLAIN');
});

it('writes raw bytes to the stream verbatim', function (): void {
    $socket = new TestableStreamSocket();
    $mem = fopen('php://memory', 'r+');
    $socket->injectStream($mem);

    $socket->write("EHLO client.example.com\r\n");

    rewind($mem);
    $written = stream_get_contents($mem);

    expect($written)->toBe("EHLO client.example.com\r\n");
});

it('throws a loud TransportException with the OS reason when the connection cannot be established', function (): void {
    // Bind an ephemeral port and close it again, so nothing is listening there
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    [, $port] = explode(':', stream_socket_get_name($server, false));
    fclose($server);

    $socket = new StreamSocket();

    $warnings = [];
    set_error_handler(function (int $errno, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });

    try {
        $socket->connect('127.0.0.1', (int) $port);
        $this->fail('Expected TransportException');
    } catch (TransportException $e) {
        expect($e->getContext())->toBe("Could not establish connection to 127.0.0.1:$port (Connection refused)");
    } finally {
        restore_error_handler();
    }

    expect($warnings)->toBeEmpty();
});

it('throws tlsFailed with the handshake reason and raises no PHP warning when STARTTLS fails', function (): void {
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    expect($server)->not->toBeFalse();

    [, $port] = explode(':', stream_socket_get_name($server, false));

    $socket = new StreamSocket();
    $socket->connect('127.0.0.1', (int) $port);

    // The "server" answers the TLS ClientHello with plain text, so the handshake fails
    $connection = stream_socket_accept($server, 2);
    fwrite($connection, str_repeat("220 this is not TLS\r\n", 20));
    fclose($connection);

    $warnings = [];
    set_error_handler(function (int $errno, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });

    try {
        $socket->enableTls();
        $this->fail('Expected TransportException');
    } catch (TransportException $e) {
        expect($e->getMessage())->toBe('TLS negotiation failed.')
            ->and($e->getContext())->toStartWith('Could not establish secure connection to 127.0.0.1 (')
            ->and($e->getContext())->toContain('SSL operation failed');
    } finally {
        restore_error_handler();
        $socket->close();
        fclose($server);
    }

    expect($warnings)->toBeEmpty();
});

it('reports $connected as false before connect and after close, and true while the stream is open', function (): void {
    $socket = new StreamSocket();

    expect($socket->connected)->toBeFalse();

    // Use a loopback server/client pair to test $connected state transitions
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    expect($server)->not->toBeFalse();

    $serverName = stream_socket_get_name($server, false);
    [, $port] = explode(':', $serverName);

    $socket->connect('127.0.0.1', (int) $port);

    expect($socket->connected)->toBeTrue();

    $socket->close();

    expect($socket->connected)->toBeFalse();

    fclose($server);
});

it('opens a plain connection for tls so that STARTTLS can upgrade it', function (): void {
    // A plain TCP listener never answers a TLS handshake, so an implicit TLS socket would hang until the timeout
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    [, $port] = explode(':', stream_socket_get_name($server, false));

    $socket = new StreamSocket();
    $started = microtime(true);
    $socket->connect('127.0.0.1', (int) $port, 'tls', Duration::fromSeconds(60));

    expect($socket->connected)->toBeTrue()
        ->and(microtime(true) - $started)->toBeLessThan(30.0);

    $socket->close();
    fclose($server);
});

it('reads the server greeting over a real loopback connection', function (): void {
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    [, $port] = explode(':', stream_socket_get_name($server, false));

    $socket = new StreamSocket();
    $socket->connect('127.0.0.1', (int) $port);

    $peer = stream_socket_accept($server, 5);
    fwrite($peer, "220 test ESMTP\r\n");

    expect($socket->read())->toBe('220 test ESMTP');

    $socket->close();
    fclose($peer);
    fclose($server);
});

it('throws and closes the socket when a reply has too many continuation lines', function (): void {
    $socket = new TestableStreamSocket();
    $mem = fopen('php://memory', 'r+');
    fwrite($mem, str_repeat("250-x\r\n", 101));
    rewind($mem);
    $socket->injectStream($mem);

    expect(fn (): string => $socket->read())->toThrow(TransportException::class)
        ->and($socket->connected)->toBeFalse();
});

it('throws and closes the socket when a reply line is too long', function (): void {
    $socket = new TestableStreamSocket();
    $mem = fopen('php://memory', 'r+');
    fwrite($mem, '250 ' . str_repeat('a', 2000) . "\r\n");
    rewind($mem);
    $socket->injectStream($mem);

    expect(fn (): string => $socket->read())->toThrow(TransportException::class)
        ->and($socket->connected)->toBeFalse();
});

it('accepts a reply of exactly the maximum number of lines', function (): void {
    $socket = new TestableStreamSocket();
    $mem = fopen('php://memory', 'r+');
    fwrite($mem, str_repeat("250-x\r\n", 99) . "250 end\r\n");
    rewind($mem);
    $socket->injectStream($mem);

    expect($socket->read())->toEndWith('250 end')
        ->and($socket->connected)->toBeTrue();
});

it('accepts a reply line of exactly the maximum length', function (): void {
    $socket = new TestableStreamSocket();
    $mem = fopen('php://memory', 'r+');
    fwrite($mem, '250 ' . str_repeat('a', 994) . "\r\n");
    rewind($mem);
    $socket->injectStream($mem);

    expect($socket->read())->toHaveLength(998)
        ->and($socket->connected)->toBeTrue();
});

it('throws when the server stalls in the middle of a reply line', function (): void {
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    [, $port] = explode(':', stream_socket_get_name($server, false));

    $previousTimeout = ini_set('default_socket_timeout', '5');
    $socket = new StreamSocket();
    $peer = null;

    try {
        $socket->connect('127.0.0.1', (int) $port, null, Duration::fromSeconds(1));
        $peer = stream_socket_accept($server, 5);
        fwrite($peer, '250 ok');

        expect(fn (): string => $socket->read())->toThrow(TransportException::class)
            ->and($socket->connected)->toBeFalse();
    } finally {
        ini_set('default_socket_timeout', (string) $previousTimeout);
        $socket->close();

        if (is_resource($peer)) {
            fclose($peer);
        }

        fclose($server);
    }
});

it('throws and closes the socket when the server does not reply within the timeout', function (): void {
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    [, $port] = explode(':', stream_socket_get_name($server, false));

    // A socket takes its default timeout when it opens, so a stall that only
    // honoured the ini would take 60s; the configured 1s must win
    $previousTimeout = ini_set('default_socket_timeout', '60');
    $socket = new StreamSocket();
    $peer = null;

    try {
        $socket->connect('127.0.0.1', (int) $port, null, Duration::fromSeconds(1));
        $peer = stream_socket_accept($server, 5);

        $started = microtime(true);

        try {
            $socket->read();
            $this->fail('Expected TransportException');
        } catch (TransportException) {
            $elapsed = microtime(true) - $started;
        }

        expect($socket->connected)->toBeFalse()
            ->and($elapsed)->toBeLessThan(30.0);
    } finally {
        ini_set('default_socket_timeout', (string) $previousTimeout);
        $socket->close();

        if (is_resource($peer)) {
            fclose($peer);
        }

        fclose($server);
    }
});

it('connects with a 30 second timeout when none is given', function (): void {
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    [, $port] = explode(':', stream_socket_get_name($server, false));

    $socket = new TestableStreamSocket();
    $socket->connect('127.0.0.1', (int) $port);

    expect($socket->appliedTimeout())->toEqual(Duration::fromSeconds(30));

    $socket->close();
    fclose($server);
});

it('times out a read after a sub-second timeout', function (): void {
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    [, $port] = explode(':', stream_socket_get_name($server, false));

    $socket = new StreamSocket();
    $peer = null;

    try {
        $socket->connect('127.0.0.1', (int) $port, null, Duration::fromMilliseconds(300));
        $peer = stream_socket_accept($server, 5);

        $started = microtime(true);

        try {
            $socket->read();
            $this->fail('Expected TransportException');
        } catch (TransportException $exception) {
            $elapsed = microtime(true) - $started;
        }

        expect($exception->getContext())->toContain('within 0.3 seconds')
            ->and($elapsed)->toBeLessThan(15.0);
    } finally {
        $socket->close();

        if (is_resource($peer)) {
            fclose($peer);
        }

        fclose($server);
    }
});

it('still reports a timed out read when the timeout is shorter than a microsecond', function (): void {
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    [, $port] = explode(':', stream_socket_get_name($server, false));

    $client = stream_socket_client("tcp://127.0.0.1:$port");
    $peer = stream_socket_accept($server, 5);

    $socket = new TestableStreamSocket();
    $socket->injectStream($client);
    $socket->applyTimeoutToStream(Duration::fromNanoseconds(500));

    expect(fn (): string => $socket->read())->toThrow(TransportException::class)
        ->and($socket->connected)->toBeFalse();

    fclose($peer);
    fclose($server);
});

it('throws InvalidDurationException before opening a socket when the timeout is negative', function (): void {
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    [, $port] = explode(':', stream_socket_get_name($server, false));

    $socket = new StreamSocket();

    expect(fn () => $socket->connect('127.0.0.1', (int) $port, null, Duration::fromSeconds(1)->negate()))
        ->toThrow(InvalidDurationException::class)
        ->and($socket->connected)->toBeFalse();

    $read = [$server];
    $write = null;
    $except = null;

    // A listener reports readable when a client is waiting to be accepted
    expect(stream_select($read, $write, $except, 0))->toBe(0);

    fclose($server);
});
