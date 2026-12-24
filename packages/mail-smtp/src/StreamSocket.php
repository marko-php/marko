<?php

declare(strict_types=1);

namespace Marko\Mail\Smtp;

use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Support\ErrorCapture;
use Marko\Core\Time\Durations;
use Marko\Mail\Exceptions\TransportException;
use Time\Duration;

class StreamSocket implements SocketInterface
{
    /** RFC 5321 4.5.3.1.5 allows 512 octets (CRLF included) per reply line; 1000 is a generous bound */
    protected const int MAX_LINE_LENGTH = 1000;

    /** Generous cap on the lines of one (multi-line) reply, far above any real EHLO answer */
    protected const int MAX_REPLY_LINES = 100;

    /** Connection and read timeout when connect() is given none */
    protected const int DEFAULT_TIMEOUT_SECONDS = 30;

    /** @var resource|null */
    protected mixed $stream = null;

    protected ?string $host = null;

    protected ?Duration $timeout = null;

    public bool $connected {
        get => $this->stream !== null;
    }

    /**
     * @throws InvalidDurationException|TransportException
     */
    public function connect(
        string $host,
        int $port,
        ?string $encryption = null,
        ?Duration $timeout = null,
    ): void {
        $timeout ??= Duration::fromSeconds(self::DEFAULT_TIMEOUT_SECONDS);
        $connectTimeout = Durations::toFloatSeconds($timeout);

        // 'tls' means STARTTLS: connect in plain text, SmtpMailerFactory upgrades the connection afterwards
        $transport = match ($encryption) {
            'ssl' => 'ssl',
            default => 'tcp',
        };

        $address = "$transport://$host:$port";
        $errno = 0;
        $errstr = '';

        // stream_socket_client() reports the OS reason both through $errstr and as a
        // PHP warning; capture the warning so it is not emitted, and fall back to it
        // when $errstr is empty (e.g. a failure before the socket is created).
        $stream = ErrorCapture::run(
            $reason,
            function () use ($address, $connectTimeout, &$errno, &$errstr): mixed {
                return stream_socket_client(
                    $address,
                    $errno,
                    $errstr,
                    $connectTimeout,
                );
            },
        );

        if ($stream === false) {
            throw TransportException::connectionFailed(
                host: $host,
                port: $port,
                reason: $errstr !== '' ? $errstr : $reason,
            );
        }

        $this->stream = $stream;
        $this->host = $host;
        $this->applyReadTimeout($timeout);
    }

    /**
     * Whole seconds and microseconds go to PHP separately, so sub-second timeouts keep their precision.
     * Microseconds round up: a positive timeout reaching PHP as 0/0 would make reads return at once instead of timing out.
     */
    protected function applyReadTimeout(
        Duration $timeout,
    ): void {
        stream_set_timeout($this->stream, $timeout->seconds, intdiv($timeout->nanoseconds + 999, 1000));
        $this->timeout = $timeout;
    }

    /**
     * Reads one (possibly multi-line) SMTP reply. Each read waits at most the timeout passed to
     * connect(), each line is capped at MAX_LINE_LENGTH bytes and a reply at MAX_REPLY_LINES lines.
     * On a timeout or an oversized reply the socket is closed before the exception is thrown.
     *
     * @throws TransportException
     */
    public function read(): string
    {
        if ($this->stream === null) {
            return '';
        }

        $response = '';
        $lineCount = 0;

        while (true) {
            $line = fgets($this->stream, self::MAX_LINE_LENGTH + 1);

            // fgets() can return the partial bytes read before a stall, so check after every read
            if (stream_get_meta_data($this->stream)['timed_out']) {
                throw TransportException::readTimedOut(host: $this->closeAndGetHost(), timeout: $this->timeout);
            }

            if ($line === false) {
                break;
            }

            // A full-size chunk with no line ending means the line is longer than the cap
            if (
                strlen($line) === self::MAX_LINE_LENGTH
                && !str_ends_with($line, "\n")
            ) {
                throw TransportException::replyTooLong(host: $this->closeAndGetHost(), limit: self::MAX_LINE_LENGTH);
            }

            if (++$lineCount > self::MAX_REPLY_LINES) {
                throw TransportException::tooManyReplyLines(
                    host: $this->closeAndGetHost(),
                    limit: self::MAX_REPLY_LINES,
                );
            }

            $response .= $line;

            // SMTP multi-line: "250-..." continues, "250 ..." terminates
            if (
                strlen($line) >= 4
                && $line[3] === ' '
            ) {
                break;
            }

            // Single-line response (no dash at position 3)
            if (strlen($line) < 4) {
                break;
            }
        }

        return rtrim($response, "\r\n");
    }

    /**
     * Closes the connection after a failed read and returns the host it was connected to.
     */
    private function closeAndGetHost(): string
    {
        $host = $this->host ?? 'unknown host';
        $this->close();

        return $host;
    }

    public function write(
        string $data,
    ): void {
        if ($this->stream === null) {
            return;
        }

        fwrite($this->stream, $data);
    }

    /**
     * Returns false when there is no open connection.
     *
     * @throws TransportException When the TLS handshake fails, with the OpenSSL reason
     */
    public function enableTls(): bool
    {
        if ($this->stream === null) {
            return false;
        }

        $result = ErrorCapture::run(
            $reason,
            fn (): bool|int => stream_socket_enable_crypto(
                $this->stream,
                true,
                STREAM_CRYPTO_METHOD_TLS_CLIENT,
            ),
        );

        if ($result !== true) {
            throw TransportException::tlsFailed(host: $this->host ?? 'unknown host', reason: $reason);
        }

        return true;
    }

    public function close(): void
    {
        if ($this->stream !== null) {
            fclose($this->stream);
            $this->stream = null;
            $this->host = null;
        }
    }
}
