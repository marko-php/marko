<?php

declare(strict_types=1);

namespace Marko\Log\Stream\Handler;

use Marko\Core\Support\ErrorCapture;
use Marko\Core\Support\StreamContext;
use Marko\Log\Contracts\LogFormatterInterface;
use Marko\Log\Contracts\LogHandlerInterface;
use Marko\Log\Exceptions\LogWriteException;
use Marko\Log\LogRecord;

/**
 * Writes each formatted record to an open stream (stderr or stdout) with write buffering off, so a
 * record reaches the platform's log collector as soon as it is logged.
 */
readonly class StreamLogHandler implements LogHandlerInterface
{
    /**
     * @param resource $stream An open, writable stream
     * @param string $name The stream's name for error messages, e.g. php://stderr
     * @throws LogWriteException When $stream is not an open stream
     */
    public function __construct(
        private mixed $stream,
        private string $name,
        private LogFormatterInterface $formatter,
    ) {
        if (
            !is_resource($this->stream)
            || get_resource_type($this->stream) !== 'stream'
        ) {
            throw LogWriteException::forStream(stream: $this->name, reason: 'not an open stream resource');
        }

        stream_set_write_buffer($this->stream, 0);
    }

    /**
     * @throws LogWriteException
     */
    public function handle(
        LogRecord $record,
    ): void {
        if (!is_resource($this->stream)) {
            throw LogWriteException::forStream(stream: $this->name, reason: 'the stream has been closed');
        }

        $line = $this->formatter->format($record);

        // Drop errors left by earlier calls so a stale one is never reported as the reason.
        StreamContext::lastReason();

        // One fwrite per record; the loop only continues after a partial write to a pipe.
        while ($line !== '') {
            // fwrite has no context parameter, so the caller's stream mode is left alone.
            $written = ErrorCapture::run($reason, fn (): int|false => fwrite($this->stream, $line));

            if (
                $written === false
                || $written === 0
            ) {
                throw LogWriteException::forStream(
                    stream: $this->name,
                    reason: $reason ?? StreamContext::lastReason() ?? 'the write was refused',
                );
            }

            $line = substr($line, $written);
        }
    }
}
