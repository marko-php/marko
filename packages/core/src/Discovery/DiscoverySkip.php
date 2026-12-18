<?php

declare(strict_types=1);

namespace Marko\Core\Discovery;

/**
 * A class file that discovery skipped because it references a Marko class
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
}
