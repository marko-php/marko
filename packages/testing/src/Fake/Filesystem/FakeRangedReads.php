<?php

declare(strict_types=1);

namespace Marko\Testing\Fake\Filesystem;

use Marko\Filesystem\Contracts\FilesystemInterface;
use Marko\Filesystem\Contracts\RangedReadInterface;
use Marko\Filesystem\Exceptions\FileNotFoundException;
use Marko\Filesystem\Exceptions\FileRangeException;
use Marko\Filesystem\Exceptions\FilesystemException;
use Marko\Filesystem\Exceptions\PathException;
use Marko\Filesystem\Stream\RangeReader;

/**
 * The ranged reads of a FakeFilesystem, with the behaviour of a real driver: a bad range or a
 * missing file throws at the call, not at the first chunk.
 */
readonly class FakeRangedReads implements RangedReadInterface
{
    public function __construct(
        private FilesystemInterface $filesystem,
    ) {}

    /**
     * @return iterable<string>
     * @throws FileNotFoundException|FileRangeException|FilesystemException|PathException
     */
    public function readRange(
        string $path,
        int $offset,
        ?int $length = null,
    ): iterable {
        if (
            $offset < 0
            || (
                $length !== null
                && $length < 1
            )
        ) {
            throw FileRangeException::invalid(path: $path, offset: $offset, length: $length);
        }

        $stream = $this->filesystem->readStream($path);
        $size = fstat($stream)['size'];

        if ($offset >= $size) {
            fclose($stream);

            throw FileRangeException::outsideFile(path: $path, offset: $offset, size: $size);
        }

        fseek($stream, $offset);

        return RangeReader::read($stream, min($length ?? $size - $offset, $size - $offset), $path);
    }
}
