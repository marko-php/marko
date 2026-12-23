<?php

declare(strict_types=1);

namespace Marko\Mcp\Upgrade;

readonly class ReleaseNotes
{
    /** Some agents cut a tool result at about 10,000 tokens */
    public const int PAGE_SIZE = 30_000;

    private const string SECTION_HEADING = '## ';

    private const string SUBSECTION_HEADING = '### ';

    public function __construct(
        public string $release,
        public string $text,
    ) {}

    /**
     * Everything before the first ## heading.
     */
    public function overview(): string
    {
        return substr($this->text, 0, array_key_first($this->sectionHeadings()));
    }

    /**
     * @return list<string> the ## headings
     */
    public function headings(): array
    {
        return array_values(array_map(
            fn (string $line): string => trim(substr($line, strlen(self::SECTION_HEADING))),
            $this->sectionHeadings(),
        ));
    }

    /**
     * The text in parts of at most PAGE_SIZE bytes. Put together, they are exactly the text.
     *
     * @return list<string>
     */
    public function pages(): array
    {
        $pages = [];
        $page = '';

        foreach ($this->pieces() as $piece) {
            if (
                $page !== ''
                && strlen($page) + strlen($piece) > self::PAGE_SIZE
            ) {
                $pages[] = $page;
                $page = '';
            }

            $page .= $piece;
        }

        $pages[] = $page;

        return $pages;
    }

    /**
     * The text cut before every ## and ### heading, and a part that is still too long after
     * blank lines. A part without a blank line that fits stays whole.
     *
     * @return list<string>
     */
    private function pieces(): array
    {
        $lines = new MarkdownText($this->text)->linesOutsideCode();
        $headings = array_filter(
            $lines,
            fn (string $line): bool => str_starts_with($line, self::SECTION_HEADING)
                || str_starts_with($line, self::SUBSECTION_HEADING),
        );
        $afterBlankLines = [];

        foreach ($lines as $offset => $line) {
            if (trim($line) === '') {
                $afterBlankLines[] = $offset + strlen($line);
            }
        }

        $pieces = [];
        $start = 0;

        foreach ([...array_keys($headings), strlen($this->text)] as $end) {
            while ($end - $start > self::PAGE_SIZE) {
                $cut = array_last(array_filter(
                    $afterBlankLines,
                    fn (int $after): bool => $after > $start
                        && $after < $end
                        && $after <= $start + self::PAGE_SIZE,
                ));

                if ($cut === null) {
                    break;
                }

                $pieces[] = substr($this->text, $start, $cut - $start);
                $start = $cut;
            }

            $pieces[] = substr($this->text, $start, $end - $start);
            $start = $end;
        }

        return $pieces;
    }

    /**
     * @return array<int, string> byte offset => heading line
     */
    private function sectionHeadings(): array
    {
        return array_filter(
            new MarkdownText($this->text)->linesOutsideCode(),
            str_starts_with(?, self::SECTION_HEADING),
        );
    }
}
