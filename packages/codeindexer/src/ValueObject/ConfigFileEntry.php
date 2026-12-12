<?php

declare(strict_types=1);

namespace Marko\CodeIndexer\ValueObject;

readonly class ConfigFileEntry
{
    /**
     * @param list<string> $openPrefixes Full keys (`mail`, `mail.from`) below which the scanner cannot
     *                                   list every key, so no key under them can be called unknown
     */
    public function __construct(
        public string $name,
        public string $module,
        public string $file,
        public array $openPrefixes = [],
    ) {}
}
