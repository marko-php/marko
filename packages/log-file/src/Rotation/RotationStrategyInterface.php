<?php

declare(strict_types=1);

namespace Marko\Log\File\Rotation;

interface RotationStrategyInterface
{
    /**
     * Get the current log file path based on the rotation strategy.
     */
    public function getCurrentPath(
        string $basePath,
        string $channel,
    ): string;

    /**
     * Whether the file is one of this strategy's files for the channel, so it may be deleted when it expires.
     * The file name is compared on its base name; a strategy must match its own naming scheme exactly.
     */
    public function ownsFile(
        string $filePath,
        string $channel,
    ): bool;

    /**
     * Check if rotation is needed for the given file.
     */
    public function needsRotation(
        string $filePath,
    ): bool;
}
