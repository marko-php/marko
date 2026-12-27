<?php

declare(strict_types=1);

namespace Marko\Core\Discovery;

/**
 * What one tokenization of a PHP file found, with the state of the file it was read in.
 */
readonly class ParsedFile
{
    /**
     * @param list<string> $classNames
     * @param ?string $namespace The first namespace of the file, an empty string when it declares none,
     *        null when it is not known yet
     */
    public function __construct(
        public string $path,
        public int $modifiedTime,
        public int $size,
        public array $classNames,
        public ?string $namespace,
    ) {}
}
