<?php

declare(strict_types=1);

namespace Marko\Filesystem\Contracts;

use Marko\Filesystem\Exceptions\FilesystemException;

/**
 * Implemented by a driver factory that builds capabilities for a disk, and by a disk put in
 * place with FilesystemManagerInterface::useDisk() that builds its own.
 */
interface DiskCapabilityFactoryInterface
{
    /**
     * Build the object that gives $disk the capability, or null when the driver
     * does not have it.
     *
     * @param class-string $capability A capability contract, such as DirectUploadInterface
     * @param array<string, mixed> $config The disk's configuration
     * @throws FilesystemException
     */
    public function createCapability(
        string $capability,
        string $diskName,
        FilesystemInterface $disk,
        array $config,
    ): ?object;
}
