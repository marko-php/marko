<?php

declare(strict_types=1);

$deployDocsPath = dirname(__DIR__) . '/.github/workflows/deploy-docs.yml';
$deployDocs = file_exists($deployDocsPath) ? file_get_contents($deployDocsPath) : '';

it('runs one docs deploy at a time so two pushes never race to push marko.build', function () use ($deployDocs): void {
    $beforeJobs = substr($deployDocs, 0, (int) strpos($deployDocs, 'jobs:'));

    expect($beforeJobs)
        ->toContain('concurrency:')
        ->toContain('group: deploy-docs');
});

it('lets a running docs deploy finish instead of cancelling it mid-push', function () use ($deployDocs): void {
    expect($deployDocs)->toContain('cancel-in-progress: false');
});

$deployDocsJob = function (string $workflow, string $id): string {
    $start = strpos($workflow, "\n  $id:\n");

    if ($start === false) {
        return '';
    }

    $rest = substr($workflow, $start + 1);

    return preg_match('/\n  [a-z-]+:\n/', $rest, $next, PREG_OFFSET_CAPTURE, 1)
        ? substr($rest, 0, $next[0][1])
        : $rest;
};

$deployDocsRunScripts = function (string $workflow): array {
    $scripts = [];
    $lines = explode("\n", $workflow);

    foreach ($lines as $index => $line) {
        if (preg_match('/^(\s*)(?:- )?run: (.*)$/', $line, $match) !== 1) {
            continue;
        }

        if (trim($match[2]) !== '|') {
            $scripts[] = $match[2];

            continue;
        }

        $script = [];
        $keyIndent = strlen($match[1]);

        for ($next = $index + 1; $next < count($lines); $next++) {
            $indent = strlen($lines[$next]) - strlen(ltrim($lines[$next]));

            if (
                trim($lines[$next]) !== ''
                && $indent <= $keyIndent
            ) {
                break;
            }

            $script[] = $lines[$next];
        }

        $scripts[] = implode("\n", $script);
    }

    return $scripts;
};

it(
    'builds the docs site in a build job that references no secrets',
    function () use ($deployDocs, $deployDocsJob): void {
        $build = $deployDocsJob($deployDocs, 'build');

        expect($build)
            ->not->toBeEmpty()
            ->toContain('npm ci')
            ->not->toContain('secrets.');
    },
);

it(
    'deploys the docs from a deploy job that needs the build job and runs no node tooling',
    function () use ($deployDocs, $deployDocsJob): void {
        $deploy = $deployDocsJob($deployDocs, 'deploy');

        expect($deploy)
            ->not->toBeEmpty()
            ->toContain('needs: build')
            ->toContain('secrets.MARKO_DOCS_TOKEN')
            ->not->toContain('npm')
            ->not->toContain('npx')
            ->not->toContain('setup-node')
            ->not->toContain('actions/checkout');
    },
);

it(
    'hands the built site from the build job to the deploy job as an artifact',
    function () use ($deployDocs, $deployDocsJob): void {
        $build = $deployDocsJob($deployDocs, 'build');
        $deploy = $deployDocsJob($deployDocs, 'deploy');
        preg_match_all('/^\s*(?:- )?uses: (\S+)/m', $deployDocs, $uses);

        expect($build)
            ->toContain('actions/upload-artifact@')
            ->toContain('path: docs/dist')
            ->toContain('if-no-files-found: error')
            ->and($deploy)
            ->toContain('actions/download-artifact@')
            ->toContain('path: docs/dist')
            ->and($uses[1])
            ->not->toBeEmpty();

        foreach ($uses[1] as $action) {
            expect($action)->toMatch('/@v\d+$/');
        }
    },
);

it(
    'does not persist the checkout token in the job that runs npm',
    function () use ($deployDocs, $deployDocsJob): void {
        $checkout = preg_split('/\n(?=      - )/', $deployDocsJob($deployDocs, 'build'));
        $checkoutStep = array_find($checkout, fn (string $step): bool => str_contains($step, 'actions/checkout'));

        expect($checkoutStep)
            ->not->toBeNull()
            ->toContain('persist-credentials: false');
    },
);

it('limits the docs workflow token to read access', function () use ($deployDocs): void {
    $beforeJobs = substr($deployDocs, 0, (int) strpos($deployDocs, "\njobs:"));

    expect($beforeJobs)->toMatch('/\npermissions:\n  contents: read(\n|$)/');
});

it(
    'passes the deploy token through env rather than inside the script',
    function () use ($deployDocs, $deployDocsJob, $deployDocsRunScripts): void {
        $scripts = $deployDocsRunScripts($deployDocs);

        expect($scripts)
            ->not->toBeEmpty()
            ->and($deployDocsJob($deployDocs, 'deploy'))
            ->toContain('MARKO_DOCS_TOKEN: ${{ secrets.MARKO_DOCS_TOKEN }}');

        foreach ($scripts as $script) {
            expect($script)->not->toContain('${{');
        }
    },
);

it(
    'pushes to marko.build with the MARKO_DOCS_TOKEN secret passed through the step env',
    function () use ($deployDocs, $deployDocsJob): void {
        expect($deployDocsJob($deployDocs, 'deploy'))
            ->toContain('MARKO_DOCS_TOKEN: ${{ secrets.MARKO_DOCS_TOKEN }}')
            ->toContain('https://x-access-token:${MARKO_DOCS_TOKEN}@github.com/markshust/marko.build.git');
    },
);

it('never hands the split token to the docs workflow', function () use ($deployDocs): void {
    expect($deployDocs)
        ->not->toContain('MARKO_SPLIT_TOKEN')
        ->not->toContain('MARKO_BUILD_PAT');
});
