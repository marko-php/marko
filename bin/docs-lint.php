<?php

declare(strict_types=1);

/*
 * docs:lint — checks the fenced PHP code blocks of the Markdown files:
 *
 * 1. In the repository README, a package README or a docs page, a `Marko\...`
 *    class that is referenced has to exist.
 * 2. In a docs page (docs-markdown/docs/), an example that is a whole file has to
 *    start with `<?php`, declare strict types, and have a namespace when it
 *    declares a class. See DocsWholeExampleScanner for what a whole file is.
 *    READMEs are not checked.
 *
 * Classes resolve through the PSR-4 maps in packages/*\/composer.json (file
 * existence only, nothing is autoloaded), so the result depends only on the
 * files in the repository and runs in well under a second.
 *
 * Fictional example modules should use a non-Marko namespace (`App\`, `Acme\`).
 * If one genuinely has to live under `Marko\`, add its namespace prefix to
 * ALLOWED_FICTIONAL_PREFIXES rather than weakening the scan.
 *
 * Usage:
 *   php bin/docs-lint.php [--docs-root=<dir>]
 *
 * --docs-root scans another directory laid out like packages/ (used by the
 * scanners' own tests); classes still resolve against the real packages.
 *
 * Both checks always run. Exits 1 after printing every problem of both, or when
 * no Markdown files are found.
 */

use Marko\Tests\Support\DocsClassReference\DocsClassReferenceScanner;
use Marko\Tests\Support\DocsClassReference\DocsWholeExampleScanner;

require_once dirname(__DIR__) . '/tests/Support/DocsClassReference/DocsClassReferenceScanner.php';
require_once dirname(__DIR__) . '/tests/Support/DocsClassReference/DocsWholeExampleScanner.php';

const ALLOWED_FICTIONAL_PREFIXES = [];

$repositoryRoot = dirname(__DIR__);
$packagesRoot = $repositoryRoot . '/packages';
$options = getopt('', ['docs-root:']);
$docsRoot = is_string($options['docs-root'] ?? null) ? rtrim($options['docs-root'], '/') : $packagesRoot;

$files = DocsClassReferenceScanner::discoverMarkdownFiles($docsRoot);

// The repository README sits one level above the packages directory.
if (is_file(dirname($docsRoot) . '/README.md')) {
    $files[] = dirname($docsRoot) . '/README.md';
}

if ($files === []) {
    fwrite(STDERR, "docs:lint found no Markdown files under $docsRoot. Refusing to pass an empty scan.\n");
    exit(1);
}

$scanner = new DocsClassReferenceScanner($packagesRoot, ALLOWED_FICTIONAL_PREFIXES);
$unresolved = $scanner->findUnresolved($files);
$incomplete = new DocsWholeExampleScanner()->findProblems(DocsWholeExampleScanner::discoverDocsPages($docsRoot));

$location = fn (array $problem): string => sprintf(
    '%s:%d',
    str_replace($repositoryRoot . '/', '', $problem['file']),
    $problem['line'],
);

foreach ($unresolved as $reference) {
    fwrite(STDERR, sprintf("%s references missing class %s\n", $location($reference), $reference['class']));
}

foreach ($incomplete as $problem) {
    fwrite(STDERR, sprintf("%s %s\n", $location($problem), $problem['problem']));
}

if ($unresolved !== []) {
    fwrite(STDERR, sprintf(
        "\ndocs:lint failed: %d missing class reference(s). Fix the docs, or the class name.\n",
        count($unresolved),
    ));
}

if ($incomplete !== []) {
    fwrite(STDERR, sprintf(
        "\ndocs:lint failed: %d problem(s) in whole-file examples. Make each one a file that can be pasted as it is.\n",
        count($incomplete),
    ));
}

if (
    $unresolved !== []
    || $incomplete !== []
) {
    exit(1);
}

echo sprintf(
    "docs:lint passed: %d Markdown files, every Marko class reference resolves and every whole-file example in the docs pages is complete.\n",
    count($files),
);
