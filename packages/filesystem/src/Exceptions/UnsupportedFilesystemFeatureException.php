<?php

declare(strict_types=1);

namespace Marko\Filesystem\Exceptions;

use Marko\Core\Exceptions\UnsupportedFeature;
use Marko\Core\Exceptions\UnsupportedFeatureExceptionInterface;
use Throwable;

/**
 * Thrown when a disk is asked for a capability its driver does not have.
 */
class UnsupportedFilesystemFeatureException extends FilesystemException implements UnsupportedFeatureExceptionInterface
{
    public function __construct(
        private readonly UnsupportedFeature $unsupportedFeature,
        ?Throwable $previous = null,
    ) {
        parent::__construct(
            message: $unsupportedFeature->message(),
            context: $unsupportedFeature->context(),
            suggestion: $unsupportedFeature->suggestion,
            previous: $previous,
        );
    }

    public static function capability(
        string $capability,
        string $disk,
        string $driver,
    ): self {
        return new self(new UnsupportedFeature(
            feature: $capability,
            driver: $driver,
            suggestion: "Use a disk whose driver supports $capability, or check the driver of disk '$disk' in config/filesystem.php",
            context: "While asking disk '$disk' (driver '$driver') for $capability",
            message: "Disk '$disk' does not support $capability: the $driver driver does not have this capability",
        ));
    }

    public function getFeature(): string
    {
        return $this->unsupportedFeature->feature;
    }

    public function getDriver(): string
    {
        return $this->unsupportedFeature->driver;
    }
}
