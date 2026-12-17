<?php

declare(strict_types=1);

namespace Marko\Filesystem\Contracts;

use Marko\Filesystem\Exceptions\FileNotFoundException;
use Marko\Filesystem\Exceptions\FileRangeException;
use Marko\Filesystem\Exceptions\FilesystemException;

/**
 * A disk that can read part of a file without reading the rest.
 */
interface RangedReadInterface
{
    /**
     * Read the bytes from $offset, up to $length bytes or to the end of the file.
     *
     * The file is opened when this method is called, not when the result is first
     * iterated, so a missing file or a bad range throws before a response has sent
     * its headers. A negative offset, a length below 1 and an offset at or past the end
     * throw. A length past the end of the file stops at the end. A source that ends
     * before the range does throws while the chunks are read.
     *
     * @return iterable<string> Chunks, in order
     * @throws FileNotFoundException|FileRangeException|FilesystemException
     */
    public function readRange(
        string $path,
        int $offset,
        ?int $length = null,
    ): iterable;
}
