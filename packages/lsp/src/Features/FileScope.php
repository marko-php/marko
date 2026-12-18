<?php

declare(strict_types=1);

namespace Marko\Lsp\Features;

readonly class FileScope
{
    /**
     * @param array<string, string> $imports alias as written => full class name
     * @param list<array{class: string, start: int, end: int}> $classImports One entry per class `use` statement,
     *        with the first class it imports and the byte offsets of the statement
     * @param array{offset: int, prefix: string} $firstImport Where the first import goes, and the text that
     *        goes in front of its `use` line
     */
    public function __construct(
        public string $namespace,
        public array $imports,
        public array $classImports,
        public array $firstImport,
    ) {}
}
