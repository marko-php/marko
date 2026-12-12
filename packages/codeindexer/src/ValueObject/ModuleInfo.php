<?php

declare(strict_types=1);

namespace Marko\CodeIndexer\ValueObject;

readonly class ModuleInfo
{
    /**
     * @param array<string, mixed> $manifest
     * @param array<string, string> $require Composer require map
     */
    public function __construct(
        public string $name,
        public string $path,
        public string $namespace,
        public array $manifest = [],
        public string $source = '',
        public ?string $templatesFor = null,
        public array $require = [],
    ) {}

    /**
     * The part of the name after the last `/` (`blog` for `acme/blog`).
     */
    public function shortName(): string
    {
        return array_last(explode('/', $this->name));
    }
}
