<?php

declare(strict_types=1);

$packagesRoot = dirname(__DIR__) . '/packages';

$packages = array_values(array_filter(
    scandir($packagesRoot),
    fn (string $entry): bool => $entry !== '.'
        && $entry !== '..'
        && is_dir($packagesRoot . '/' . $entry),
));

it('creates .gitattributes in every package directory', function () use ($packagesRoot, $packages): void {
    expect($packages)->not->toBeEmpty();

    foreach ($packages as $package) {
        $path = $packagesRoot . '/' . $package . '/.gitattributes';
        expect(file_exists($path))->toBeTrue("Missing .gitattributes in packages/$package");
    }
});

it('excludes tests/ directory from exports', function () use ($packagesRoot, $packages): void {
    foreach ($packages as $package) {
        $path = $packagesRoot . '/' . $package . '/.gitattributes';
        $content = file_get_contents($path);
        expect($content)->toContain('/tests')
            ->toContain('export-ignore');
    }
});

it('excludes .gitattributes itself from exports', function () use ($packagesRoot, $packages): void {
    foreach ($packages as $package) {
        $path = $packagesRoot . '/' . $package . '/.gitattributes';
        $content = file_get_contents($path);
        expect($content)->toContain('/.gitattributes')
            ->toContain('export-ignore');
    }
});

it('excludes .gitignore from exports if present', function () use ($packagesRoot, $packages): void {
    foreach ($packages as $package) {
        // skeleton is the project template (type:project): it intentionally ships its
        // .gitignore to generated projects and therefore must NOT export-ignore it.
        if ($package === 'skeleton') {
            continue;
        }

        $path = $packagesRoot . '/' . $package . '/.gitattributes';
        $content = file_get_contents($path);
        expect($content)->toContain('/.gitignore')
            ->toContain('export-ignore');
    }
});

it(
    'excludes phpunit.xml or phpunit.xml.dist from exports if present',
    function () use ($packagesRoot, $packages): void {
        foreach ($packages as $package) {
            // skeleton is the project template (type:project): it ships its phpunit.xml
            // to new projects and therefore must NOT export-ignore it.
            if ($package === 'skeleton') {
                continue;
            }

            $path = $packagesRoot . '/' . $package . '/.gitattributes';
            $content = file_get_contents($path);
            $hasPhpunit = str_contains($content, '/phpunit.xml');
            expect($hasPhpunit)->toBeTrue("packages/$package/.gitattributes missing phpunit.xml export-ignore");
        }
    },
);

it('creates or updates root .gitattributes for the monorepo', function (): void {
    $rootPath = dirname(__DIR__) . '/.gitattributes';
    expect(file_exists($rootPath))->toBeTrue('Root .gitattributes should exist');

    $content = file_get_contents($rootPath);
    expect($content)->toContain('text=auto')
        ->toContain('*.php')
        ->toContain('eol=lf');
});

it(
    'creates LICENSE (MIT) in every package directory with copyright Devtomic LLC',
    function () use ($packagesRoot, $packages): void {
        expect($packages)->not->toBeEmpty();

        foreach ($packages as $package) {
            $path = $packagesRoot . '/' . $package . '/LICENSE';
            expect(file_exists($path))->toBeTrue("Missing LICENSE in packages/$package");

            $content = file_get_contents($path);
            expect($content)->toContain('MIT License')
                ->toContain('Copyright (c) Devtomic LLC')
                ->toContain('Permission is hereby granted');
        }
    },
);

it('has package options in bug report issue template', function () use ($packagesRoot, $packages): void {
    $templatePath = $packagesRoot . '/../.github/ISSUE_TEMPLATE/bug_report.yml';
    $content = file_get_contents($templatePath);
    preg_match_all('/^        - (.+)$/m', $content, $matches);
    $options = $matches[1];

    foreach ($packages as $package) {
        expect($options)->toContain($package);
    }
});

it('has package options in feature request issue template', function () use ($packagesRoot, $packages): void {
    $templatePath = $packagesRoot . '/../.github/ISSUE_TEMPLATE/feature_request.yml';
    $content = file_get_contents($templatePath);
    preg_match_all('/^        - (.+)$/m', $content, $matches);
    $options = $matches[1];

    foreach ($packages as $package) {
        expect($options)->toContain($package);
    }
});

it('updates the root LICENSE file with copyright Devtomic LLC', function (): void {
    $rootPath = dirname(__DIR__) . '/LICENSE';
    expect(file_exists($rootPath))->toBeTrue('Root LICENSE should exist');

    $content = file_get_contents($rootPath);
    expect($content)->toContain('MIT License')
        ->toContain('Copyright (c) Devtomic LLC')
        ->toContain('Permission is hereby granted');
});

it('requires php ^8.6.0 in every package composer.json', function () use ($packagesRoot, $packages): void {
    foreach ($packages as $package) {
        $composer = json_decode(file_get_contents($packagesRoot . '/' . $package . '/composer.json'), true);
        $actual = $composer['require']['php'] ?? 'nothing';

        expect($actual)->toBe('^8.6.0', "packages/$package/composer.json requires php $actual, expected ^8.6.0");
    }
});

it('requires php ^8.6.0 in the root composer.json', function (): void {
    $composer = json_decode(file_get_contents(dirname(__DIR__) . '/composer.json'), true);
    $actual = $composer['require']['php'] ?? 'nothing';

    expect($actual)->toBe('^8.6.0', "composer.json requires php $actual, expected ^8.6.0");
});

it('emits php ^8.6.0 from both create-module composer.json templates', function (): void {
    $assets = dirname(__DIR__) . '/packages/claude-plugins/plugins/marko-skills/skills/create-module/assets';

    foreach (['composer.json.tmpl', 'composer.json.monorepo.tmpl'] as $template) {
        $composer = json_decode(file_get_contents($assets . '/' . $template), true);
        $actual = $composer['require']['php'] ?? 'nothing';

        expect($composer)->not->toBeNull("$template is not valid JSON")
            ->and($actual)->toBe('^8.6.0', "$template requires php $actual, expected ^8.6.0");
    }
});

/**
 * Package lock files tracked by git under the given repository root.
 *
 * Asks git's index rather than the filesystem: a lock file that is ignored and
 * untracked is harmless and must not fail the guard.
 *
 * @return list<string>
 */
function trackedPackageLockFiles(
    string $repositoryRoot,
): array {
    $process = proc_open(
        ['git', 'ls-files', '--', 'packages/*/composer.lock'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $repositoryRoot,
    );

    if (!is_resource($process)) {
        throw new RuntimeException('Could not start git to list tracked package lock files');
    }

    fclose($pipes[0]);
    $output = (string) stream_get_contents($pipes[1]);
    $error = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);

    if ($exitCode !== 0) {
        throw new RuntimeException("git ls-files failed in $repositoryRoot (exit $exitCode): $error");
    }

    return array_values(array_filter(explode("\n", $output)));
}

it('tracks no composer.lock inside any package', function (): void {
    $tracked = trackedPackageLockFiles(dirname(__DIR__));

    expect($tracked)->toBeEmpty('Packages are libraries and must not commit a lock file: ' . implode(', ', $tracked));
});

/**
 * Builds a throwaway git repository holding packages/<name>/composer.lock files.
 *
 * @param list<string> $tracked packages whose lock file is committed to the index
 * @param list<string> $untracked packages whose lock file exists on disk only
 */
function createLockFixtureRepository(
    array $tracked,
    array $untracked = [],
): string {
    $root = sys_get_temp_dir() . '/marko-lock-guard-' . bin2hex(random_bytes(8));

    foreach ([...$tracked, ...$untracked] as $package) {
        mkdir("$root/packages/$package", 0o777, true);
        file_put_contents("$root/packages/$package/composer.lock", '{}');
    }

    $git = fn (string $arguments): string => (string) shell_exec(
        'cd ' . escapeshellarg($root) . ' && git -c user.email=t@example.com -c user.name=t ' . $arguments . ' 2>&1',
    );

    $git('init -q');

    foreach ($tracked as $package) {
        $git('add -f ' . escapeshellarg("packages/$package/composer.lock"));
    }

    return $root;
}

function removeLockFixtureRepository(
    string $root,
): void {
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($items as $item) {
        if (
            $item->isDir()
            && !$item->isLink()
        ) {
            rmdir($item->getPathname());
        } else {
            unlink($item->getPathname());
        }
    }

    rmdir($root);
}

it('names the package that ships a composer.lock', function (): void {
    $root = createLockFixtureRepository(tracked: ['alpha', 'beta'], untracked: ['gamma']);

    try {
        $tracked = trackedPackageLockFiles($root);
    } finally {
        removeLockFixtureRepository($root);
    }

    expect($tracked)->toBe(['packages/alpha/composer.lock', 'packages/beta/composer.lock']);
});

it('ignores an untracked composer.lock in a package directory', function (): void {
    $root = createLockFixtureRepository(tracked: [], untracked: ['alpha']);

    try {
        $tracked = trackedPackageLockFiles($root);
    } finally {
        removeLockFixtureRepository($root);
    }

    expect($tracked)->toBeEmpty();
});

it('requires pest 5', function (): void {
    $composer = json_decode(file_get_contents(dirname(__DIR__) . '/composer.json'), true);
    $actual = $composer['require-dev']['pestphp/pest'] ?? 'nothing';

    expect($actual)->toBe('^5.3', "composer.json requires pestphp/pest $actual, expected ^5.3");
});

it(
    'uses the root pest constraint in every composer.json that requires pest',
    function () use ($packagesRoot, $packages): void {
        $root = json_decode(file_get_contents(dirname(__DIR__) . '/composer.json'), true);
        $expected = $root['require-dev']['pestphp/pest'];
        $assets = $packagesRoot . '/claude-plugins/plugins/marko-skills/skills/create-module/assets';
        $files = [
            $assets . '/composer.json.tmpl',
            $assets . '/composer.json.monorepo.tmpl',
        ];

        foreach ($packages as $package) {
            $files[] = $packagesRoot . '/' . $package . '/composer.json';
        }

        $checked = 0;

        foreach ($files as $file) {
            $composer = json_decode(file_get_contents($file), true);
            expect($composer)->not->toBeNull("$file is not valid JSON");

            if (!isset($composer['require-dev']['pestphp/pest'])) {
                continue;
            }

            $checked++;
            expect($composer['require-dev']['pestphp/pest'])
                ->toBe(
                    $expected,
                    "$file requires pestphp/pest {$composer['require-dev']['pestphp/pest']}, expected $expected",
                );
        }

        expect($checked)->toBeGreaterThan(0);
    },
);

it('conflicts with pest versions below 5 in marko/testing', function () use ($packagesRoot): void {
    $composer = json_decode(file_get_contents($packagesRoot . '/testing/composer.json'), true);

    expect($composer['conflict']['pestphp/pest'] ?? 'nothing')->toBe('<5.0');
});
