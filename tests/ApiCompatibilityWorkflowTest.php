<?php

declare(strict_types=1);

$workflowPath = dirname(__DIR__) . '/.github/workflows/api-compatibility.yml';
$workflow = file_exists($workflowPath) ? (string) file_get_contents($workflowPath) : '';

// The text of the `run` block, without its indentation
$runBlock = static function () use ($workflow): string {
    $found = preg_match('/^        run: \|\n((?:(?:          .*)?\n)+)/m', $workflow, $match);

    return $found === 1 ? (string) preg_replace('/^          /m', '', $match[1]) : '';
};

// Runs the block as GitHub does (bash -e), with `php` replaced by a function that prints its arguments
$runScript = static function (array $environment, int $exitCode = 0) use ($runBlock): array {
    $process = proc_open(
        ['bash', '-e', '-c', "php() { printf '%s\\n' \"\$@\"; return $exitCode; }\n" . $runBlock()],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        dirname(__DIR__),
        [...getenv(), ...$environment],
    );
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    array_map(fclose(?), $pipes);

    return [proc_close($process), $output];
};

it(
    'runs the API check on every pull request, also when its title or labels change',
    function () use ($workflow): void {
        $trigger = substr($workflow, 0, (int) strpos($workflow, 'jobs:'));

        expect($trigger)
            ->toContain("name: API compatibility\n")
            ->toContain("  pull_request:\n    types: [opened, synchronize, reopened, edited, labeled, unlabeled]\n")
            ->not->toContain('pull_request_target')
            ->not->toContain('paths:')
            ->toContain("group: api-compatibility-\${{ github.ref }}\n  cancel-in-progress: true\n")
            ->and(substr_count($workflow, 'runs-on: ubuntu-latest'))->toBe(1)
            ->and($workflow)->toContain('php tools/api-check.php');
    },
);

it('compares the merge commit with the base commit it was merged into', function () use ($workflow): void {
    expect($workflow)
        // No ref: the default is GitHub's merge commit, and depth 2 includes its first parent
        ->toContain("uses: actions/checkout@v7\n        with:\n          fetch-depth: 2\n")
        ->not->toMatch('/^\s+ref:/m')
        ->not->toContain('base.sha')
        ->toMatch("/php tools\/api-check\.php .*'HEAD\^1' HEAD$/m");
});

it(
    'allows breaking changes for the breaking label or a pull request that declares a break',
    function () use ($workflow, $runScript): void {
        $plain = ['HAS_BREAKING_LABEL' => 'false', 'PR_TITLE' => 'fix: a bug', 'PR_BODY' => 'No break.'];
        $strict = "tools/api-check.php\nHEAD^1\nHEAD\n";
        $allowed = "tools/api-check.php\n--allow-breaking\nHEAD^1\nHEAD\n";

        expect($workflow)
            ->toContain("HAS_BREAKING_LABEL: \${{ contains(github.event.pull_request.labels.*.name, 'breaking') }}\n")
            ->not->toContain('continue-on-error')
            ->not->toContain('|| true')
            ->and($runScript($plain))->toBe([0, $strict])
            ->and($runScript([...$plain, 'HAS_BREAKING_LABEL' => 'true']))->toBe([0, $allowed])
            ->and($runScript([...$plain, 'PR_TITLE' => 'feat!: a change']))->toBe([0, $allowed])
            ->and($runScript([...$plain, 'PR_BODY' => "Text\nBREAKING CHANGE: gone"]))->toBe([0, $allowed])
            // The exit code of the check is the exit code of the step
            ->and($runScript($plain, 1)[0])->toBe(1)
            ->and($runScript($plain, 2)[0])->toBe(2);
    },
);

it('passes the label, title and body through the environment', function () use ($workflow, $runBlock): void {
    expect($workflow)
        ->toContain(
            "        env:\n"
            . "          HAS_BREAKING_LABEL: \${{ contains(github.event.pull_request.labels.*.name, 'breaking') }}\n"
            . "          PR_TITLE: \${{ github.event.pull_request.title }}\n"
            . "          PR_BODY: \${{ github.event.pull_request.body }}\n"
            . "        run: |\n",
        )
        ->and($runBlock())
        ->toContain('is-breaking-pr.sh')
        // Untrusted text is never written into the script itself
        ->not->toContain('${{');
});

it('grants the workflow read access to contents only', function () use ($workflow): void {
    expect($workflow)
        ->toContain("\npermissions:\n  contents: read\n\n")
        ->and(substr_count($workflow, 'permissions:'))->toBe(1)
        ->and($workflow)->not->toMatch('/: write(-all)?$/m');
});

it('pins PHP 8.6 and the major version of each action', function () use ($workflow): void {
    preg_match_all('/uses: (\S+)/', $workflow, $matches);

    expect($matches[1])->toBe(['actions/checkout@v7', 'shivammathur/setup-php@v2', 'ramsey/composer-install@v4'])
        ->and($workflow)
        // The options of the Lint job in ci.yml
        ->toContain("php-version: '8.6'\n          extensions: sockets\n          coverage: none\n")
        ->toContain("composer-options: --ignore-platform-req=ext-imagick\n")
        // The check needs the installed dependencies
        ->and(strpos($workflow, 'ramsey/composer-install'))
        ->toBeLessThan(strpos($workflow, 'php tools/api-check.php'));
});
