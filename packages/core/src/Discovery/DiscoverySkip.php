<?php

declare(strict_types=1);

namespace Marko\Core\Discovery;

/**
 * A class that discovery skipped, in one file, because it references a class
 * from a package that its module suggests and that is not installed.
 */
readonly class DiscoverySkip
{
    public function __construct(
        public string $filePath,
        public string $className,
        public string $missingClass,
        public string $missingPackage,
    ) {}

    /**
     * One file can skip several classes, so a skip is identified by its file and its class.
     */
    public function key(): string
    {
        return "$this->filePath:$this->className";
    }
}
