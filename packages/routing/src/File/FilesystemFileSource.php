<?php

declare(strict_types=1);

namespace Marko\Routing\File;

use Marko\Filesystem\Contracts\FilesystemInterface;
use Marko\Filesystem\Contracts\RangedReadInterface;
use Marko\Filesystem\Exceptions\FilesystemException;
use Marko\Filesystem\Exceptions\UnsupportedFilesystemFeatureException;

/**
 * A file on a marko/filesystem disk (local, S3, ...). The whole file streams through readStream(); a
 * range comes from readRange() when the disk has ranged reads, else readStream() skips to it.
 *
 * Needs marko/filesystem, which marko/routing only suggests:
 * `composer require marko/filesystem` plus a driver such as marko/filesystem-local.
 */
readonly class FilesystemFileSource implements FileSourceInterface
{
    public function __construct(
        private FilesystemInterface $filesystem,
        private string $path,
        private ResourceChunkReader $resourceChunkReader = new ResourceChunkReader(),
    ) {}

    /**
     * @throws FilesystemException
     */
    public function size(): int
    {
        return $this->filesystem->size($this->path);
    }

    /**
     * @throws FilesystemException
     */
    public function lastModified(): int
    {
        return $this->filesystem->lastModified($this->path);
    }

    /**
     * @throws FilesystemException
     */
    public function mimeType(): string
    {
        return $this->filesystem->mimeType($this->path);
    }

    public function filename(): string
    {
        return basename($this->path);
    }

    /**
     * @return iterable<string>
     * @throws FilesystemException
     */
    public function stream(
        int $offset = 0,
        ?int $length = null,
    ): iterable {
        if (
            $this->filesystem instanceof RangedReadInterface
            && (
                $offset > 0
                || $length !== null
            )
        ) {
            try {
                return $this->filesystem->readRange($this->path, $offset, $length);
            } catch (UnsupportedFilesystemFeatureException) {
                // The default filesystem forwards to a disk without ranged reads: skip instead.
            }
        }

        return $this->resourceChunkReader->read($this->filesystem->readStream($this->path), $offset, $length);
    }
}
