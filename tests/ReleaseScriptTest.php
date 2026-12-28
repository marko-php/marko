<?php

declare(strict_types=1);

use PHPUnit\Framework\Assert;

$root = dirname(__DIR__);
$script = $root . '/bin/release.sh';

/**
 * The parent environment without anything that would make the child act as a paratest worker,
 * pick another PHP, or point git at a repository other than the fixture.
 *
 * @return array<string, string>
 */
function releaseScriptEnvironment(): array
{
    return array_filter(
        getenv(),
        fn (string $name): bool => !in_array(
            $name,
            ['PARATEST', 'TEST_TOKEN', 'UNIQUE_TEST_TOKEN', 'PHP_BIN', 'GIT_DIR', 'GIT_WORK_TREE', 'GIT_INDEX_FILE'],
            true,
        )
            && !str_starts_with($name, 'PEST_PARALLEL'),
        ARRAY_FILTER_USE_KEY,
    );
}

/**
 * @param list<string> $command
 * @return array{exitCode: int, output: string}
 */
function releaseScriptProcess(
    array $command,
    string $directory,
): array {
    $process = proc_open(
        $command,
        [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes,
        $directory,
        releaseScriptEnvironment(),
    );
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    return ['exitCode' => proc_close($process), 'output' => $output];
}

/**
 * A repository with one commit on develop, no main branch and no remote, so a release
 * that gets past its checks stops at "git checkout main" without changing anything.
 */
function releaseScriptRepository(): string
{
    $directory = sys_get_temp_dir() . '/marko-release-' . bin2hex(random_bytes(8));
    mkdir($directory);

    $commands = [
        ['git', 'init', '-b', 'develop'],
        [
            'git', '-c', 'user.name=Test', '-c', 'user.email=test@example.com', '-c', 'commit.gpgsign=false',
            'commit', '--allow-empty', '--no-verify', '-m', 'initial',
        ],
    ];

    foreach ($commands as $command) {
        $result = releaseScriptProcess($command, $directory);
        Assert::assertSame(0, $result['exitCode'], $result['output']);
    }

    return $directory;
}

/** Writes the 0.19 upgrade page and an index with the given content into the fixture. */
function releaseScriptUpgradeDocs(
    string $directory,
    string $index,
): void {
    $guides = $directory . '/packages/docs-markdown/docs/guides';
    mkdir($guides . '/upgrading', recursive: true);
    file_put_contents($guides . '/upgrading/0-19.md', "# Upgrading to 0.19\n");
    file_put_contents($guides . '/upgrading.md', $index);
}

function releaseScriptRemoveDirectory(
    string $directory,
): void {
    $entries = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($entries as $entry) {
        if (
            $entry->isDir()
            && !$entry->isLink()
        ) {
            rmdir($entry->getPathname());

            continue;
        }

        unlink($entry->getPathname());
    }

    rmdir($directory);
}

describe('upgrade page check', function () use ($script): void {
    beforeEach(function (): void {
        $this->repository = releaseScriptRepository();
    });

    afterEach(function (): void {
        releaseScriptRemoveDirectory($this->repository);
    });

    it('stops a minor release when the upgrade page is missing', function () use ($script): void {
        ['exitCode' => $exitCode, 'output' => $output] = releaseScriptProcess(
            ['bash', $script, '0.19.0'],
            $this->repository,
        );

        expect($exitCode)->toBe(1, $output)
            ->and(str_contains($output, 'Error:'))->toBeTrue($output)
            ->and(str_contains($output, 'upgrade notes'))->toBeTrue($output)
            ->and(str_contains($output, 'Merging develop into main'))->toBeFalse($output);
    });

    it('names the missing upgrade page path and the release skill step in the error', function () use ($script): void {
        ['output' => $output] = releaseScriptProcess(['bash', $script, '0.19.0'], $this->repository);

        $error = 'Error: Release 0.19.0 needs its page of upgrade notes: '
            . 'packages/docs-markdown/docs/guides/upgrading/0-19.md not found.';
        $suggestion = 'Run the /release skill, whose step "Write or refresh the upgrade page" writes it.';

        expect(str_contains($output, $error))->toBeTrue($output)
            ->and(str_contains($output, $suggestion))->toBeTrue($output);
    });

    it('stops a minor release when the index does not link the upgrade page', function () use ($script): void {
        releaseScriptUpgradeDocs($this->repository, "- [0.18](/docs/guides/upgrading/0-18/)\n");

        ['exitCode' => $exitCode, 'output' => $output] = releaseScriptProcess(
            ['bash', $script, '0.19.0'],
            $this->repository,
        );

        $error = 'Error: packages/docs-markdown/docs/guides/upgrading.md does not list the upgrade page '
            . '(expected a link to /docs/guides/upgrading/0-19/).';

        expect($exitCode)->toBe(1, $output)
            ->and(str_contains($output, $error))->toBeTrue($output)
            ->and(str_contains($output, 'Write or refresh the upgrade page'))->toBeTrue($output)
            ->and(str_contains($output, 'Merging develop into main'))->toBeFalse($output);
    });

    it('passes the upgrade page check when the page exists and the index links it', function () use ($script): void {
        releaseScriptUpgradeDocs($this->repository, "- [0.19](/docs/guides/upgrading/0-19/)\n");

        ['output' => $output] = releaseScriptProcess(['bash', $script, '0.19.0'], $this->repository);

        $success = '  ✓ Upgrade page: packages/docs-markdown/docs/guides/upgrading/0-19.md';

        expect(str_contains($output, $success))->toBeTrue($output)
            ->and(str_contains($output, 'Merging develop into main'))->toBeTrue($output);
    });

    it('does not check for an upgrade page on a patch release', function () use ($script): void {
        ['output' => $output] = releaseScriptProcess(['bash', $script, '0.19.1'], $this->repository);

        expect(str_contains($output, 'Merging develop into main'))->toBeTrue($output)
            ->and(stripos($output, 'upgrad'))->toBeFalse($output);
    });
});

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

it('checks the upgrade page before switching branches', function () use ($script): void {
    $contents = file_get_contents($script);

    $upgradeCheck = strpos($contents, 'needs its page of upgrade notes');
    $checkout = strpos($contents, 'git checkout main');

    expect($upgradeCheck)->toBeInt()
        ->and($checkout)->toBeInt()
        ->and($upgradeCheck)->toBeLessThan($checkout);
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
