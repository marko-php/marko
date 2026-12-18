<?php

declare(strict_types=1);

namespace Marko\Lsp\Features;

/**
 * Converts between LSP positions (UTF-16 code units per line) and byte offsets of a document.
 */
readonly class DocumentPositions
{
    public function __construct(
        private string $text,
    ) {}

    public function offsetAt(
        int $line,
        int $character,
    ): int {
        $offset = 0;

        for ($current = 0; $current < $line; $current++) {
            $newline = strpos($this->text, "\n", $offset);

            if ($newline === false) {
                return strlen($this->text);
            }

            $offset = $newline + 1;
        }

        $end = strpos($this->text, "\n", $offset);
        $end = $end === false
            ? strlen($this->text)
            : $end;

        if (
            $end > $offset
            && $this->text[$end - 1] === "\r"
        ) {
            $end--;
        }

        $units = 0;

        while (
            $offset < $end
            && $units < $character
        ) {
            $length = $this->characterLength($offset);
            $units += $length === 4
                ? 2
                : 1;
            $offset += $length;
        }

        return min($offset, $end);
    }

    /**
     * @return array{line: int, character: int}
     */
    public function positionAt(
        int $offset,
    ): array {
        $before = substr($this->text, 0, $offset);
        $lineStart = strrpos($before, "\n");
        $lineStart = $lineStart === false
            ? 0
            : $lineStart + 1;
        $character = 0;

        for ($index = $lineStart; $index < $offset; $index += $length) {
            $length = $this->characterLength($index);
            $character += $length === 4
                ? 2
                : 1;
        }

        return [
            'line' => substr_count($before, "\n"),
            'character' => $character,
        ];
    }

    private function characterLength(
        int $offset,
    ): int {
        $byte = ord($this->text[$offset]);

        return match (true) {
            $byte >= 0xF0 => 4,
            $byte >= 0xE0 => 3,
            $byte >= 0xC0 => 2,
            default => 1,
        };
    }
}
