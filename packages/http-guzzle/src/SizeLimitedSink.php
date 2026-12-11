<?php

declare(strict_types=1);

namespace Marko\Http\Guzzle;

use Marko\Http\Exceptions\ResponseTooLargeException;
use RuntimeException;

/**
 * A Guzzle sink that refuses to hold more than $maxBytes of response body.
 *
 * The sink is a plain php://temp stream with a write filter (SizeLimitFilter) that
 * counts the bytes. The first write that would pass the limit is not consumed, so
 * cURL sees a short write and aborts the transfer, and the sink remembers that it
 * overflowed. Callers check that flag, because Guzzle reports the aborted transfer
 * as a generic error.
 */
class SizeLimitedSink
{
    /** @var resource */
    private $stream;

    private int $written = 0;

    private bool $exceeded = false;

    /**
     * @throws RuntimeException
     */
    public function __construct(
        public readonly int $maxBytes,
    ) {
        SizeLimitFilter::register();

        $stream = fopen('php://temp', 'r+');

        if (
            $stream === false
            || stream_filter_append($stream, SizeLimitFilter::NAME, STREAM_FILTER_WRITE, $this) === false
        ) {
            throw new RuntimeException('Could not open the response buffer for max_response_bytes.');
        }

        $this->stream = $stream;
    }

    /**
     * The stream to hand to Guzzle as its 'sink' option.
     *
     * @return resource
     */
    public function stream()
    {
        return $this->stream;
    }

    /**
     * Guzzle does not close a sink resource it was handed, so the owner must.
     * Safe to call more than once.
     */
    public function close(): void
    {
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }
    }

    /**
     * Forgets everything written so far, for the next response in a redirect chain.
     */
    public function reset(): void
    {
        ftruncate($this->stream, 0);
        rewind($this->stream);
        $this->written = 0;
        $this->exceeded = false;
    }

    /**
     * Counts $length more bytes; false (and the exceeded flag) once they would pass the limit.
     */
    public function accept(
        int $length,
    ): bool {
        if ($this->written + $length > $this->maxBytes) {
            $this->exceeded = true;

            return false;
        }

        $this->written += $length;

        return true;
    }

    /**
     * @throws ResponseTooLargeException
     */
    public function throwIfExceeded(
        ?int $statusCode,
    ): void {
        if ($this->exceeded) {
            throw ResponseTooLargeException::exceeded($this->maxBytes, $statusCode);
        }
    }
}
