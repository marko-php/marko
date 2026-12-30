<?php

declare(strict_types=1);

namespace Marko\Tests\Support\DocsClassReference;

use RuntimeException;

/**
 * Finds the fenced PHP code blocks of a Markdown file, including indented and
 * longer fences. A block left open runs to the end of the file.
 */
class MarkdownPhpBlocks
{
    /**
     * @return list<array{line: int, info: string, code: array<int, string>}> `line` is the
     *     line of the opening fence, `info` what follows `php` on it, and `code` the lines
     *     of the block keyed by their line number
     */
    public static function read(
        string $file,
    ): array {
        $lines = file($file, FILE_IGNORE_NEW_LINES);

        if ($lines === false) {
            throw new RuntimeException("Unable to read Markdown file: $file");
        }

        $blocks = [];
        $block = null;
        $fence = '';

        foreach ($lines as $index => $line) {
            $trimmed = ltrim($line);

            if ($block === null) {
                if (preg_match('/^(`{3,}|~{3,})\s*php\b(.*)$/i', $trimmed, $match) === 1) {
                    $block = ['line' => $index + 1, 'info' => trim($match[2]), 'code' => []];
                    $fence = $match[1];
                }

                continue;
            }

            if (
                str_starts_with($trimmed, $fence)
                && trim(substr($trimmed, strlen($fence))) === ''
            ) {
                $blocks[] = $block;
                $block = null;

                continue;
            }

            $block['code'][$index + 1] = $line;
        }

        if ($block !== null) {
            $blocks[] = $block;
        }

        return $blocks;
    }
}
