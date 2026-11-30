<?php

declare(strict_types=1);

namespace Marko\ErrorsSimple;

/**
 * Extracts code snippets from source files for display in error reports.
 */
class CodeSnippetExtractor
{
    /**
     * Extract lines of code surrounding a specific line number.
     *
     * @param string $filePath Path to the source file
     * @param int $lineNumber The target line number (1-indexed)
     * @param int $context Number of lines to include before and after
     * @return array{lines: array<int, string>, errorLine: int}
     */
    public function extract(
        string $filePath,
        int $lineNumber,
        int $context = 5,
    ): array {
        if (
            !file_exists($filePath)
            || !is_readable($filePath)
        ) {
            return [
                'lines' => [],
                'errorLine' => $lineNumber,
            ];
        }

        $fileLines = file($filePath, FILE_IGNORE_NEW_LINES);

        if ($fileLines === false) {
            return [
                'lines' => [],
                'errorLine' => $lineNumber,
            ];
        }

        $startLine = max(1, $lineNumber - $context);
        $endLine = $lineNumber + $context;

        $lines = [];

        foreach (array_slice($fileLines, $startLine - 1, $endLine - $startLine + 1) as $offset => $line) {
            $lines[$startLine + $offset] = rtrim($line);
        }

        return [
            'lines' => $lines,
            'errorLine' => $lineNumber,
        ];
    }
}
