<?php

declare(strict_types=1);

namespace Marko\Routing\Tests\Support;

use Marko\Filesystem\Contracts\FilesystemInterface;
use Marko\Filesystem\Contracts\FilesystemManagerInterface;
use Marko\Filesystem\Exceptions\UnsupportedFilesystemFeatureException;

/**
 * A manager with one default disk that answers capability() like the real manager:
 * the disk itself when it has the capability, else the unsupported exception.
 */
readonly class SingleDiskManager implements FilesystemManagerInterface
{
    public function __construct(
        private FilesystemInterface $disk,
    ) {}

    public function disk(
        ?string $name = null,
    ): FilesystemInterface {
        return $this->disk;
    }

    public function useDisk(
        ?string $name,
        FilesystemInterface $disk,
    ): void {}

    public function capability(
        string $capability,
        ?string $disk = null,
    ): object {
        if ($this->disk instanceof $capability) {
            return $this->disk;
        }

        throw UnsupportedFilesystemFeatureException::capability(
            capability: $capability,
            disk: 'local',
            driver: $this->disk::class,
        );
    }
}
