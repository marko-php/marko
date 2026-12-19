<?php

declare(strict_types=1);

$workflowPath = dirname(__DIR__) . '/.github/workflows/split.yml';
$workflowContent = file_exists($workflowPath) ? file_get_contents($workflowPath) : '';

$jobSection = function (string $job) use ($workflowContent): string {
    $start = strpos($workflowContent, "\n  $job:\n");
    expect($start)->not->toBeFalse();

    $end = preg_match('/\n  [a-z-]+:\n/', $workflowContent, $match, PREG_OFFSET_CAPTURE, $start + 1)
        ? $match[0][1]
        : strlen($workflowContent);

    return substr($workflowContent, $start, $end - $start);
};

$runScripts = function () use ($workflowContent): array {
    preg_match_all(
        '/^( *)(?:- )?run: (\|[-+]?)?(.*)$/m',
        $workflowContent,
        $matches,
        PREG_SET_ORDER | PREG_OFFSET_CAPTURE,
    );

    return array_map(function (array $match) use ($workflowContent): string {
        if ($match[2][0] === '') {
            return $match[3][0];
        }

        $rest = substr($workflowContent, $match[0][1] + strlen($match[0][0]));
        $indent = strlen($match[1][0]);
        preg_match('/\A(?:\n(?: {' . ($indent + 1) . ',}.*)?)*/', $rest, $block);

        return $block[0];
    }, $matches);
};

$stepContaining = function (string $section, string $needle): string {
    $steps = preg_split('/\n(?=      - )/', $section);
    $found = array_values(array_filter($steps, fn (string $step): bool => str_contains($step, $needle)));
    expect($found)->toHaveCount(1);

    return $found[0];
};

it('creates a split workflow at .github/workflows/split.yml', function () use ($workflowPath): void {
    expect(file_exists($workflowPath))->toBeTrue();
});

it('triggers on tag push matching semver pattern', function () use ($workflowContent): void {
    expect($workflowContent)->toContain("tags: ['[0-9]*']");
});

it('triggers on push to main and develop branches', function () use ($workflowContent): void {
    expect($workflowContent)->toContain('branches: [main, develop]');
});

it('dynamically discovers packages from the packages directory', function () use ($workflowContent): void {
    expect($workflowContent)->toContain('ls packages/');
});

it('splits each package subdirectory to its own repository', function () use ($workflowContent): void {
    expect($workflowContent)->toContain('splitsh-lite')
        ->toContain('packages/${PACKAGE}');
});

it('tags each split repository with the same version tag on tag push', function () use ($workflowContent): void {
    expect($workflowContent)->toContain('refs/tags/')
        ->toContain('refs/tags/${TAG}');
});

it('pushes branch updates to split repos on branch push', function () use ($workflowContent): void {
    expect($workflowContent)->toContain('refs/heads/${BRANCH}');
});

it(
    'pushes each split with the MARKO_SPLIT_TOKEN secret passed through the step env',
    function () use ($jobSection, $stepContaining): void {
        $step = $stepContaining($jobSection('split'), 'name: Split and push');

        expect($step)
            ->toContain('MARKO_SPLIT_TOKEN: ${{ secrets.MARKO_SPLIT_TOKEN }}')
            ->toContain('https://x-access-token:${MARKO_SPLIT_TOKEN}@github.com/${SPLIT_ORG}/marko-${PACKAGE}.git');
    },
);

it(
    'creates missing split repos with the MARKO_SPLIT_TOKEN secret',
    function () use ($jobSection, $stepContaining): void {
        $step = $stepContaining($jobSection('setup'), 'name: Create missing split repos');

        expect($step)
            ->toContain('GH_TOKEN: ${{ secrets.MARKO_SPLIT_TOKEN }}')
            ->toContain('./bin/create-split-repos.sh');
    },
);

it('never hands the docs deploy token to the split workflow', function () use ($workflowContent): void {
    expect($workflowContent)
        ->not->toContain('MARKO_DOCS_TOKEN')
        ->not->toContain('MARKO_BUILD_PAT');
});

it(
    'configures the target organization as an environment variable for easy changes',
    function () use ($workflowContent): void {
        expect($workflowContent)->toContain('SPLIT_ORG: marko-php');
    },
);

it('retries the Packagist update on transient upstream failures', function () use ($workflowContent): void {
    // All 92 split jobs POST to Packagist within the same second, so a release
    // reliably trips its rate limits. 0.8.5 lost 8 packages to a burst of 500s
    // that the single un-retried curl surfaced as a hard job failure.
    expect($workflowContent)->toContain('update_with_retry');
});

it('treats 5xx, 429, and curl transport errors as retryable', function () use ($workflowContent): void {
    expect($workflowContent)->toContain('000|429|5??)');
});

it(
    'backs off between Packagist retries with jitter so they do not re-collide',
    function () use ($workflowContent): void {
        // Every job fails at the same instant, so a fixed backoff would just line
        // the retries up again on the same second.
        expect($workflowContent)->toContain('RANDOM')
            ->toContain('sleep "$delay"');
    },
);

it(
    'notifies Packagist with the safe token secret',
    function () use ($jobSection, $stepContaining): void {
        $step = $stepContaining($jobSection('split'), 'name: Notify Packagist');

        expect($step)
            ->toContain('PACKAGIST_SAFE_TOKEN: ${{ secrets.PACKAGIST_SAFE_TOKEN }}')
            ->toContain('Authorization: Bearer markshust:${PACKAGIST_SAFE_TOKEN}');
    },
);

it('never gives the main Packagist token to the split workflow', function () use ($workflowContent): void {
    // The only allowed mention is the hint telling the maintainer which token to use locally.
    expect(preg_match('/PACKAGIST_(?!SAFE_)TOKEN(?!=<main API token>)/', $workflowContent))->toBe(0);
});

it('never calls create-package from CI', function () use ($workflowContent): void {
    expect($workflowContent)->not->toContain('create-package');
});

it(
    'fails an unregistered package with the local register-packagist command',
    function () use ($jobSection, $stepContaining): void {
        $step = $stepContaining($jobSection('split'), 'name: Notify Packagist');
        $start = strpos($step, 'if [[ "$HTTP" == "404" ]]; then');

        expect($start)->toBeInt();

        $branch = substr($step, $start, strpos($step, "\n          fi\n", $start) - $start);

        expect($branch)
            ->toContain('marko/${PACKAGE}')
            ->toContain(
                'PACKAGIST_USERNAME=markshust PACKAGIST_TOKEN=<main API token> ./bin/register-packagist.sh ${PACKAGE}',
            )
            ->toContain('re-run the failed job')
            ->toContain('exit 1');
    },
);

it(
    'fails the job on any non-2xx Packagist response once retries are exhausted',
    function () use ($workflowContent): void {
        // Retrying means the curl can no longer abort the step itself, so a
        // transport failure arrives here as 000 — numerically zero, and waved
        // through by a `-ge 400` test as if it had succeeded.
        expect($workflowContent)->toContain('2??)')
            ->toContain('exit 1');
    },
);

it('clears the response file between attempts', function () use ($workflowContent): void {
    // curl leaves it untouched when it cannot connect, which otherwise reports
    // the previous attempt's body as though it belonged to this one.
    expect($workflowContent)->toContain(': > "$RESP_FILE"');
});

it('never interpolates an expression inside a run script', function () use ($runScripts): void {
    $scripts = $runScripts();

    expect(implode("\n", $scripts))->toContain('splitsh-lite --prefix')
        ->toContain('update_with_retry')
        ->and(array_filter($scripts, fn (string $script): bool => str_contains($script, '${{')))->toBeEmpty();
});

it('passes the package name to scripts through the split job env', function () use ($jobSection): void {
    $job = $jobSection('split');
    $env = substr($job, 0, strpos($job, "    steps:\n"));

    expect($env)->toContain("\n    env:\n")
        ->toContain("\n      PACKAGE: \${{ matrix.package }}\n");
});

it(
    'rejects package directory names with unexpected characters before any step holds the token',
    function () use ($jobSection): void {
        $setup = $jobSection('setup');
        $validation = strpos($setup, '^[a-z0-9-]+$');

        expect($validation)->toBeInt()
            ->and(strpos($setup, 'actions/checkout'))->toBeLessThan($validation)
            ->and($validation)->toBeLessThan(strpos($setup, 'create-split-repos.sh'))
            ->and($validation)->toBeLessThan(strpos($setup, 'secrets.MARKO_SPLIT_TOKEN'));
    },
);

it('limits the split workflow token to read access', function () use ($workflowContent): void {
    $header = substr($workflowContent, 0, strpos($workflowContent, "\njobs:\n"));

    expect($workflowContent)->toContain('name: Split Packages')
        ->and($header)->toContain("\npermissions:\n  contents: read\n");
});

it(
    'downloads splitsh-lite once in the setup job and checks its pinned sha256 before sharing it',
    function () use ($jobSection, $stepContaining): void {
        $setup = $jobSection('setup');
        $step = $stepContaining($setup, 'name: Download splitsh-lite');

        expect(preg_match('/SPLITSH_LITE_SHA256: [0-9a-f]{64}\n/', $step))->toBe(1)
            ->and($step)->toContain('gh release download v1.0.1 --repo splitsh/lite --pattern lite_linux_amd64.tar.gz')
            ->toContain('GH_TOKEN: ${{ github.token }}')
            ->toContain('for attempt in')
            ->toContain('"${SPLITSH_LITE_SHA256}  lite_linux_amd64.tar.gz" | sha256sum -c -')
            ->and(strpos($setup, 'sha256sum -c'))->toBeLessThan(strpos($setup, 'actions/upload-artifact'))
            ->and($stepContaining($setup, 'actions/upload-artifact'))->toContain('name: splitsh-lite');
    },
);

it(
    'installs splitsh-lite in each split job from the artifact, never from the internet',
    function () use ($jobSection, $stepContaining): void {
        $split = $jobSection('split');
        $step = $stepContaining($split, 'name: Install splitsh-lite');

        expect($stepContaining($split, 'actions/download-artifact'))->toContain('name: splitsh-lite')
            ->and(strpos($split, 'actions/download-artifact'))->toBeLessThan(
                strpos($split, 'name: Install splitsh-lite'),
            )
            ->and($split)->not->toContain('splitsh/lite/releases')
            ->not->toContain('gh release download')
            ->and($step)->not->toMatch('/\|\s*tar/');
    },
);

it(
    'checks the same pinned sha256 again in each split job before extracting',
    function () use ($jobSection, $stepContaining): void {
        $step = $stepContaining($jobSection('split'), 'name: Install splitsh-lite');
        $download = $stepContaining($jobSection('setup'), 'name: Download splitsh-lite');
        preg_match('/SPLITSH_LITE_SHA256: ([0-9a-f]{64})\n/', $step, $installed);
        preg_match('/SPLITSH_LITE_SHA256: ([0-9a-f]{64})\n/', $download, $downloaded);

        expect($installed[1] ?? null)->toBe($downloaded[1] ?? 'missing')
            ->and($step)->toContain('"${SPLITSH_LITE_SHA256}  lite_linux_amd64.tar.gz" | sha256sum -c -')
            ->and(strpos($step, 'sha256sum -c'))->toBeLessThan(strpos($step, 'tar x'));
    },
);
