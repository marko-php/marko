<?php

declare(strict_types=1);

namespace Marko\DocsMarkdown;

use FilesystemIterator;
use Marko\DocsMarkdown\Exceptions\DocsMarkdownException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class MarkdownRepository
{
    public function __construct(
        private readonly string $docsPath,
    ) {}

    public function getDocsPath(): string
    {
        return $this->docsPath;
    }

    /** @return list<string> page IDs (relative paths without .md extension) */
    public function listAllPages(): array
    {
        $pages = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->docsPath, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if ($file->getExtension() === 'md') {
                $relative = str_replace($this->docsPath . DIRECTORY_SEPARATOR, '', $file->getPathname());
                $pages[] = str_replace([DIRECTORY_SEPARATOR, '.md'], ['/', ''], $relative);
            }
        }

        sort($pages);

        return $pages;
    }

    /** @throws DocsMarkdownException */
    public function getRawMarkdown(
        string $id,
    ): string {
        $filePath = $this->docsPath . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $id) . '.md';

        $resolvedCandidate = realpath($filePath);

        if ($resolvedCandidate !== false) {
            $resolvedRoot = realpath($this->docsPath);

            if (
                $resolvedRoot === false
                || !str_starts_with($resolvedCandidate, $resolvedRoot . DIRECTORY_SEPARATOR)
            ) {
                throw DocsMarkdownException::pathTraversal(id: $id, docsPath: $this->docsPath);
            }
        }

        if (!file_exists($filePath)) {
            throw DocsMarkdownException::pageNotFound(id: $id, docsPath: $this->docsPath);
        }

        return (string) file_get_contents($filePath);
    }
}
