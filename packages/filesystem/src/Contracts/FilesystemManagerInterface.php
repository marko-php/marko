<?php

declare(strict_types=1);

namespace Marko\Filesystem\Contracts;

use JsonException;
use Marko\Filesystem\Exceptions\FilesystemException;
use Marko\Filesystem\Exceptions\UnsupportedFilesystemFeatureException;

interface FilesystemManagerInterface
{
    /**
     * Get a disk by name, or the default disk when the name is null.
     */
    public function disk(?string $name = null): FilesystemInterface;

    /**
     * Replace the named disk (the default disk when null) for the rest of the process.
     *
     * disk($name) returns this instance from now on, whether or not the disk was already built.
     */
    public function useDisk(
        ?string $name,
        FilesystemInterface $disk,
    ): void;

    /**
     * Get the object that gives a disk a capability, such as DirectUploadInterface.
     *
     * @template T of object
     * @param class-string<T> $capability
     * @return T
     * @throws UnsupportedFilesystemFeatureException|FilesystemException|JsonException
     */
    public function capability(
        string $capability,
        ?string $disk = null,
    ): object;
}
