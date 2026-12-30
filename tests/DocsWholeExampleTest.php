<?php

declare(strict_types=1);

use Marko\Tests\Support\DocsClassReference\DocsWholeExampleScanner;

require_once __DIR__ . '/Support/DocsClassReference/DocsWholeExampleScanner.php';

/*
 * Tests the whole-example check of `composer docs:lint` against fixtures. Tests
 * do not read documentation.
 */

/**
 * @return list<string> "line: problem" for every problem in the fixture page
 */
function wholeExampleProblems(
    string $page,
): array {
    $file = __DIR__ . '/Fixtures/DocsWholeExample/packages/docs-markdown/docs/' . $page;

    return array_map(
        fn (array $problem): string => $problem['line'] . ': ' . $problem['problem'],
        new DocsWholeExampleScanner()->findProblems([$file]),
    );
}

it('reports a whole class without an opening tag, strict types, or a namespace', function (): void {
    expect(wholeExampleProblems('bare-class.md'))->toBe([
        '3: does not start with `<?php`',
        '3: has no `declare(strict_types=1);`',
        '3: has no namespace',
    ]);
});

it(
    'reports a titled config file without an opening tag and strict types, and asks for no namespace',
    function (): void {
        expect(wholeExampleProblems('config-file.md'))->toBe([
            '3: does not start with `<?php`',
            '3: has no `declare(strict_types=1);`',
        ]);
    },
);

it('accepts complete files', function (): void {
    expect(wholeExampleProblems('complete.md'))->toBeEmpty();
});

it('ignores pieces of a file, loose statements, and untitled arrays', function (): void {
    expect(wholeExampleProblems('pieces.md'))->toBeEmpty();
});

it('asks for strict types in any example that has an opening tag', function (): void {
    expect(wholeExampleProblems('opening-tag.md'))->toBe([
        '3: has no `declare(strict_types=1);`',
        '12: does not start with `<?php`',
    ]);
});

it('checks docs pages and leaves READMEs alone', function (): void {
    $packagesRoot = __DIR__ . '/Fixtures/DocsWholeExample/packages';

    expect(DocsWholeExampleScanner::discoverDocsPages($packagesRoot))->toBe([
        $packagesRoot . '/docs-markdown/docs/bare-class.md',
        $packagesRoot . '/docs-markdown/docs/complete.md',
        $packagesRoot . '/docs-markdown/docs/config-file.md',
        $packagesRoot . '/docs-markdown/docs/opening-tag.md',
        $packagesRoot . '/docs-markdown/docs/pieces.md',
    ]);
});
