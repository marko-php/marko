<?php

declare(strict_types=1);

use Marko\Mcp\Upgrade\ReleaseNotes;

it('gives the intro and the section headings of a page', function (): void {
    $overview = "\nIntro.\n\n### A detail of the intro\n\n| Change | Affects you if |\n\n";
    $release = new ReleaseNotes(
        '0.9',
        $overview . "## Requirements\n\n### PHP\n\nText.\n\n## Tests in `0.9`\r\n\nText.\n",
    );

    expect($release->overview())->toBe($overview)
        ->and($release->headings())->toBe(['Requirements', 'Tests in `0.9`']);
});

it('gives the whole text as the overview of a page without section headings', function (): void {
    $text = "\nMost apps need no code changes.\n\n- **One thing** to check.\n\n### A detail\n";
    $release = new ReleaseNotes('0.9', $text);

    expect($release->overview())->toBe($text)
        ->and($release->headings())->toBeEmpty();
});

it('ignores headings inside code blocks', function (): void {
    $examples = <<<'MARKDOWN'
    Intro.

    ```bash title=".env"
    # a comment
    ## not a section
    ```

    1. A step:

       ```php
       ```php
    ### From a comment
    ## not a section
       ```

    ````markdown
    ```
    ## not a section, three backticks do not close four
    ````

    ~~~~
    ```
    ## not a section
    ~~~
    ## not a section
    ~~~~~

    ```inline code``` at the start of a line opens nothing.

    ## A section

    Text.

    MARKDOWN;
    $release = new ReleaseNotes('0.9', $examples);

    expect($release->headings())->toBe(['A section'])
        ->and($release->overview())->toBe(strstr($examples, '## A section', true))
        ->and(implode('', $release->pages()))->toBe($examples);
});

it('splits a long page before a heading into parts that join to the exact text', function (): void {
    // A paragraph of exactly $bytes bytes, with the blank line after it
    $paragraph = fn (int $bytes): string => str_repeat('x', $bytes - 2) . "\n\n";
    $intro = "\n0.9 changes.\n\n" . $paragraph(1_000);
    $beforeCode = "## Code\n\n" . $paragraph(28_000);
    // Its blank lines and its ## line would all still fit on the page before
    $code = "```md\n\n## not a cut\n\n" . str_repeat('z', 3_000) . "\n```\n\n";
    // Longer than two pages: cut after the last blank line that fits, more than once
    $longStart = "## Long\n\n" . $paragraph(12_000) . $paragraph(12_000);
    $longMiddle = $paragraph(12_000) . $paragraph(12_000);
    $longEnd = $paragraph(12_000) . $paragraph(12_000);
    $detail = "### Detail\n\n" . $paragraph(6_000);
    $small = "## Small\n\nDone: ü.\n";
    $text = $intro . $beforeCode . $code . $longStart . $longMiddle . $longEnd . $detail . $small;

    $pages = new ReleaseNotes('0.9', $text)->pages();

    expect($pages)->toBe([
        $intro . $beforeCode,
        $code . $longStart,
        $longMiddle,
        $longEnd,
        $detail . $small,
    ])
        ->and(implode('', $pages))->toBe($text);

    // The cut is before a ## or ### heading, although a later blank line would still fit
    foreach (['##', '###'] as $level) {
        $one = "\n$level One\n\n" . $paragraph(20_000);
        $two = "$level Two\n\n" . $paragraph(5_000) . $paragraph(10_000);

        expect(new ReleaseNotes('0.9', $one . $two)->pages())->toBe([$one, $two]);
    }

    // A page holds up to 30,000 bytes, and not one more
    $first = "\n0.9 changes.\n\n" . $paragraph(19_985);
    $exact = "## Exact\n\n" . $paragraph(9_990);
    $over = "## Exact\n\n" . $paragraph(9_991);

    expect(new ReleaseNotes('0.9', $first . $exact)->pages())->toBe([$first . $exact])
        ->and(new ReleaseNotes('0.9', $first . $over)->pages())->toBe([$first, $over]);

    // Without a blank line that fits, a piece stays whole
    $start = "\n0.9 changes.\n\n";
    $wall = "## Wall\n" . str_repeat('x', 40_000) . "\n";

    expect(new ReleaseNotes('0.9', $start . $wall)->pages())->toBe([$start, $wall])
        ->and(new ReleaseNotes('0.9', $wall)->pages())->toBe([$wall]);
});
