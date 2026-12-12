<?php

declare(strict_types=1);

namespace Marko\Translation\File\Loader;

/**
 * Holds the registered translation namespaces. It is shared, so a namespace added through
 * one loader instance is visible to every other, whichever type the caller asked for.
 */
class NamespaceRegistry
{
    /** @var array<string, string> */
    private array $paths = [];

    public function add(
        string $namespace,
        string $path,
    ): void {
        $this->paths[$namespace] = $path;
    }

    public function find(
        string $namespace,
    ): ?string {
        return $this->paths[$namespace] ?? null;
    }
}
