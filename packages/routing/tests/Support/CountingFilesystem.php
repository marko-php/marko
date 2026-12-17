<?php

declare(strict_types=1);

namespace Marko\Routing\Tests\Support;

use Marko\Filesystem\Contracts\DirectoryListingInterface;
use Marko\Filesystem\Contracts\FilesystemInterface;
use Marko\Filesystem\Local\Filesystem\LocalFilesystem;
use Marko\Filesystem\Values\FileInfo;

/**
 * A disk that is only a FilesystemInterface (no ranged reads), over a local
 * directory, counting how often readStream() was called.
 */
class CountingFilesystem implements FilesystemInterface
{
    public int $readStreamCalls = 0;

    public function __construct(
        protected readonly LocalFilesystem $inner,
    ) {}

    public function exists(
        string $path,
    ): bool {
        return $this->inner->exists($path);
    }

    public function isFile(
        string $path,
    ): bool {
        return $this->inner->isFile($path);
    }

    public function isDirectory(
        string $path,
    ): bool {
        return $this->inner->isDirectory($path);
    }

    public function info(
        string $path,
    ): FileInfo {
        return $this->inner->info($path);
    }

    public function read(
        string $path,
    ): string {
        return $this->inner->read($path);
    }

    public function readStream(
        string $path,
    ): mixed {
        $this->readStreamCalls++;

        return $this->inner->readStream($path);
    }

    public function write(
        string $path,
        string $contents,
        array $options = [],
    ): bool {
        return $this->inner->write($path, $contents, $options);
    }

    public function writeStream(
        string $path,
        mixed $resource,
        array $options = [],
    ): bool {
        return $this->inner->writeStream($path, $resource, $options);
    }

    public function append(
        string $path,
        string $contents,
    ): bool {
        return $this->inner->append($path, $contents);
    }

    public function delete(
        string $path,
    ): bool {
        return $this->inner->delete($path);
    }

    public function copy(
        string $source,
        string $destination,
    ): bool {
        return $this->inner->copy($source, $destination);
    }

    public function move(
        string $source,
        string $destination,
    ): bool {
        return $this->inner->move($source, $destination);
    }

    public function size(
        string $path,
    ): int {
        return $this->inner->size($path);
    }

    public function lastModified(
        string $path,
    ): int {
        return $this->inner->lastModified($path);
    }

    public function mimeType(
        string $path,
    ): string {
        return $this->inner->mimeType($path);
    }

    public function listDirectory(
        string $path = '/',
    ): DirectoryListingInterface {
        return $this->inner->listDirectory($path);
    }

    public function makeDirectory(
        string $path,
    ): bool {
        return $this->inner->makeDirectory($path);
    }

    public function deleteDirectory(
        string $path,
    ): bool {
        return $this->inner->deleteDirectory($path);
    }

    public function setVisibility(
        string $path,
        string $visibility,
    ): bool {
        return $this->inner->setVisibility($path, $visibility);
    }

    public function visibility(
        string $path,
    ): string {
        return $this->inner->visibility($path);
    }
}
