<?php

declare(strict_types=1);

namespace Marko\Mcp\Upgrade;

/**
 * Markdown that knows which of its lines are code, so that a heading in an example is not taken
 * for one of the page.
 */
readonly class MarkdownText
{
    /** Backticks after the opening ones make it inline code, not a fence */
    private const string FENCE = '/^\s*(`{3,}(?=[^`]*$)|~{3,})(.*)$/';

    public function __construct(
        private string $markdown,
    ) {}

    /**
     * The lines outside fenced code blocks, each with its line ending, keyed by byte offset.
     *
     * @return array<int, string>
     */
    public function linesOutsideCode(): array
    {
        $lines = [];
        $offset = 0;
        $fence = null;

        foreach (preg_split('/(?<=\n)/', $this->markdown, flags: PREG_SPLIT_NO_EMPTY) as $line) {
            $isFence = preg_match(self::FENCE, rtrim($line), $matches) === 1;

            if ($fence !== null) {
                // Closed by at least as many of the same character, with nothing after them
                if (
                    $isFence
                    && str_starts_with($matches[1], $fence)
                    && $matches[2] === ''
                ) {
                    $fence = null;
                }
            } elseif ($isFence) {
                $fence = $matches[1];
            } else {
                $lines[$offset] = $line;
            }

            $offset += strlen($line);
        }

        return $lines;
    }
}
