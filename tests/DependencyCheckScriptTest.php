<?php

declare(strict_types=1);

const DEPS_CHECK_SCRIPT = __DIR__ . '/../bin/deps-check.sh';

/**
 * Runs bin/deps-check.sh in a throwaway project whose `composer` is a stub, so no test touches the network.
 *
 * @param array<int, array{name: string, version: string, latest: string}> $outdated
 * @return array{exit: int, output: string}
 */
function runDepsCheck(
    array $outdated = [],
    int $auditExit = 0,
    string $auditOutput = 'No security vulnerability advisories found.',
): array {
    $project = sys_get_temp_dir() . '/marko-deps-' . bin2hex(random_bytes(8));
    mkdir($project . '/fakebin', 0o777, true);
    mkdir($project . '/packages/demo', 0o777, true);

    file_put_contents($project . '/composer.json', json_encode([
        'name' => 'marko/fake-root',
        'require' => ['php' => '^8.6', 'ext-json' => '*', 'marko/core' => '*', 'vendor/declared' => '^1.0'],
        'require-dev' => ['vendor/dev-tool' => '^2.0'],
    ]));
    file_put_contents($project . '/packages/demo/composer.json', json_encode([
        'name' => 'marko/demo',
        'require' => ['vendor/package-dep' => '^3.0'],
    ]));
    file_put_contents($project . '/audit.txt', $auditOutput);
    file_put_contents($project . '/outdated.json', json_encode(['installed' => $outdated]));
    file_put_contents($project . '/fakebin/composer', <<<SH
        #!/bin/sh
        case "\$1" in
            audit) cat '$project/audit.txt'; exit $auditExit ;;
            outdated) cat '$project/outdated.json' ;;
            *) echo "unexpected composer command: \$*" >&2; exit 99 ;;
        esac
        SH);
    chmod($project . '/fakebin/composer', 0o755);

    $environment = array_filter(
        getenv(),
        fn (string $name): bool => !in_array($name, ['PARATEST', 'TEST_TOKEN', 'UNIQUE_TEST_TOKEN'], true)
            && !str_starts_with($name, 'PEST_PARALLEL'),
        ARRAY_FILTER_USE_KEY,
    );
    $environment['PATH'] = $project . '/fakebin:' . ($environment['PATH'] ?? '/usr/bin:/bin');

    $process = proc_open(
        ['bash', DEPS_CHECK_SCRIPT],
        [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes,
        $project,
        $environment,
    );
    $output = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $exit = proc_close($process);

    exec('rm -rf ' . escapeshellarg($project));

    return ['exit' => $exit, 'output' => $output];
}

it('passes when no declared dependency is a major version behind', function (): void {
    $result = runDepsCheck();

    expect($result['exit'])->toBe(0, $result['output'])
        ->and($result['output'])->toContain('latest major');
});

it('fails and names the package when a declared dependency is a major version behind', function (): void {
    $result = runDepsCheck([['name' => 'vendor/declared', 'version' => '1.4.0', 'latest' => '2.0.1']]);

    expect($result['exit'])->toBe(1, $result['output'])
        ->and($result['output'])->toContain('vendor/declared 1.4.0 -> 2.0.1');
});

it('ignores an undeclared package that is a major version behind', function (): void {
    $result = runDepsCheck([['name' => 'vendor/transitive', 'version' => '1.0.0', 'latest' => '2.0.0']]);

    expect($result['exit'])->toBe(0, $result['output'])
        ->and($result['output'])->not->toContain('vendor/transitive');
});

it('does not confuse a declared package with one whose name merely contains it', function (): void {
    $result = runDepsCheck([
        ['name' => 'vendor/declared-extra', 'version' => '1.0.0', 'latest' => '2.0.0'],
        ['name' => 'other/vendor/declared', 'version' => '1.0.0', 'latest' => '2.0.0'],
        ['name' => 'vendor/declare', 'version' => '1.0.0', 'latest' => '2.0.0'],
    ]);

    expect($result['exit'])->toBe(0, $result['output']);
});

it('fails when composer audit reports an advisory', function (): void {
    $result = runDepsCheck(auditExit: 1, auditOutput: 'Found 1 security vulnerability advisory affecting 1 package.');

    expect($result['exit'])->not->toBe(0, $result['output'])
        ->and($result['output'])->toContain('Found 1 security vulnerability advisory');
});
