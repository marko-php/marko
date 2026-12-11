<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$script = $root . '/bin/release.sh';

it('prints a summary of what was released and next steps', function () use ($script): void {
    $contents = file_get_contents($script);

    expect($contents)->toContain('Released ${TAG}')
        ->and($contents)->toContain('Next steps')
        ->and($contents)->toContain('Packagist')
        ->and($contents)->toContain('GitHub Actions');
});

it('pushes the tag to origin', function () use ($script): void {
    $contents = file_get_contents($script);

    expect($contents)->toContain('git push origin "$TAG"');
});

it('creates an annotated git tag with version as tag name', function () use ($script): void {
    $contents = file_get_contents($script);

    expect($contents)->toContain('TAG="${VERSION}"')
        ->and($contents)->toContain('git tag -a "$TAG"')
        ->and($contents)->toContain('-m "Release ${VERSION}"');
});

it('runs the test suite and aborts if tests fail', function () use ($script): void {
    $contents = file_get_contents($script);

    expect($contents)->toContain('vendor/bin/pest -c phpunit.xml --parallel')
        ->and($contents)->toContain('Tests failed')
        ->and($contents)->toContain('Fix failing tests before releasing');
});

it(
    'gives the release test run\'s parallel workers the same memory limit as composer test',
    function () use ($script): void {
        $contents = file_get_contents($script);

        expect($contents)->toContain('--passthru-php="-d memory_limit=2G"');
    },
);

it('runs every test group including integration-destructive before releasing', function () use ($script): void {
    $contents = file_get_contents($script);

    expect($contents)->not->toContain('--exclude-group')
        ->and($contents)->not->toContain('--group');
});

it('validates the tag does not already exist', function () use ($script): void {
    $contents = file_get_contents($script);

    expect($contents)->toContain('git rev-parse')
        ->and($contents)->toContain('already exists');
});

it('validates the working directory is clean (no uncommitted changes)', function () use ($script): void {
    $contents = file_get_contents($script);

    expect($contents)->toContain('git diff --quiet')
        ->and($contents)->toContain('git diff --cached --quiet')
        ->and($contents)->toContain('uncommitted changes');
});

it('validates the current branch is main', function () use ($script): void {
    $contents = file_get_contents($script);

    expect($contents)->toContain('git checkout main')
        ->and($contents)->toContain('git merge develop');
});

it('validates semver format (rejects invalid versions like 1.0 or v1.0.0)', function () use ($script): void {
    $contents = file_get_contents($script);

    // Verify semver regex is present and correct
    expect($contents)->toContain('^[0-9]+\.[0-9]+\.[0-9]+$')
        ->and($contents)->toContain('Invalid version format')
        ->and($contents)->toContain('Expected X.Y.Z');
});

it('reads the version ID through the PHP_BIN override', function () use ($script): void {
    $contents = file_get_contents($script);

    expect($contents)->toContain('PHP_BIN="${PHP_BIN:-php}"')
        ->and($contents)->toContain('"$PHP_BIN" -r \'echo PHP_VERSION_ID;\'')
        ->and($contents)->toContain('"$PHP_BIN" -r \'echo PHP_VERSION;\'');
});

it('has no patch-level minimum now that the floor is 8.6.0', function () use ($script): void {
    $contents = file_get_contents($script);

    expect($contents)->not->toContain('80513')
        ->and($contents)->not->toContain('required (found ${PHP_VERSION}). Set PHP_BIN or install');
});

it('rejects interpreters outside the PHP 8.6 line with their own message', function () use ($script): void {
    $contents = file_get_contents($script);
    $message = 'Error: Releases are cut on PHP 8.6 (found ${PHP_VERSION}). Set PHP_BIN to a PHP 8.6 binary.';

    expect($contents)->toContain('PHP_VERSION_ID < 80600')
        ->and($contents)->toContain('PHP_VERSION_ID >= 80700')
        ->and($contents)->toContain($message);
});

it('no longer names PHP 8.5 anywhere in the release script', function () use ($script): void {
    expect(file_get_contents($script))->not->toContain('8.5');
});

it('checks the PHP version before switching branches', function () use ($script): void {
    $contents = file_get_contents($script);

    $phpCheck = strpos($contents, 'echo PHP_VERSION_ID;');
    $checkout = strpos($contents, 'git checkout main');

    expect($phpCheck)->toBeInt()
        ->and($checkout)->toBeInt()
        ->and($phpCheck)->toBeLessThan($checkout);
});

it('derives repo from git remote for gh release create', function () use ($script): void {
    $contents = file_get_contents($script);

    expect($contents)->toContain('GH_REPO=$(git remote get-url origin')
        ->and($contents)->toContain('--repo "$GH_REPO"');
});

it('creates bin/release.sh with version argument validation', function () use ($script): void {
    expect(file_exists($script))->toBeTrue('bin/release.sh does not exist')
        ->and(is_executable($script))->toBeTrue('bin/release.sh is not executable');

    // Running without arguments should exit non-zero with usage message
    $output = [];
    $exitCode = 0;
    exec(escapeshellarg($script) . ' 2>&1', $output, $exitCode);
    $outputStr = implode("\n", $output);

    expect($exitCode)->not->toBe(0)
        ->and($outputStr)->toContain('0.1.0');
});
