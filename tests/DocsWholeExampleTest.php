<?php

declare(strict_types=1);

use Marko\Tests\Support\DocsClassReference\DocsWholeExampleScanner;

require_once __DIR__ . '/Support/DocsClassReference/DocsWholeExampleScanner.php';
require_once __DIR__ . '/Support/DocsClassReference/runDocsLint.php';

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

it('checks docs pages, package READMEs, and the repository README', function (): void {
    $result = runDocsLint('--docs-root=' . __DIR__ . '/Fixtures/DocsWholeExample/packages');

    expect($result['exitCode'])->toBe(1)
        ->and($result['output'])
        ->toContain('docs-markdown/docs/bare-class.md:3 has no namespace')
        ->toContain('packages/demo/README.md:5 has no namespace')
        ->toContain('DocsWholeExample/README.md:5 has no namespace');
});
