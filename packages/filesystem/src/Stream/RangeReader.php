<?php

declare(strict_types=1);

namespace Marko\Filesystem\Stream;

use Generator;
use Marko\Core\Support\ErrorCapture;
use Marko\Filesystem\Exceptions\FileRangeException;

/**
 * Reads a fixed number of bytes from a stream handle in chunks.
 */
class RangeReader
{
    private const int CHUNK_SIZE = 65536;

    /**
     * Read at most $length bytes in 64 KB chunks and close the handle when done.
     *
     * A network handle may return less than was asked for: that is not the end.
     * Only an empty or failed read before $length bytes were read is.
     *
     * @param resource $handle An open stream
     * @return Generator<int, string>
     * @throws FileRangeException When the handle ends before $length bytes were read
     */
    public static function read(
        mixed $handle,
        int $length,
        string $path,
    ): Generator {
        try {
            $remaining = $length;

            while ($remaining > 0) {
                $chunk = ErrorCapture::run(
                    $reason,
                    fn (): string|false => fread($handle, min(self::CHUNK_SIZE, $remaining)),
                );

                if (
                    $chunk === false
                    || $chunk === ''
                ) {
                    throw FileRangeException::shortRead(
                        path: $path,
                        expected: $length,
                        read: $length - $remaining,
                        reason: $reason,
                    );
                }

                $remaining -= strlen($chunk);

                yield $chunk;
            }
        } finally {
            fclose($handle);
        }
    }
}
