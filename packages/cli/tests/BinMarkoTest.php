<?php

declare(strict_types=1);

$binMarkoPath = dirname(__DIR__) . '/bin/marko';

it('has PHP shebang line for direct execution', function () use ($binMarkoPath) {
    $content = file_get_contents($binMarkoPath);

    expect($content)->toStartWith('#!/usr/bin/env php');
});

it('requires own autoloader for Marko\\Cli classes', function () use ($binMarkoPath) {
    $content = file_get_contents($binMarkoPath);

    // Should check multiple autoloader locations
    expect($content)->toContain('__DIR__')
        ->and($content)->toContain('vendor/autoload.php')
        ->and($content)->toContain('require')
        ->and($content)->toContain('file_exists');
});

it('instantiates CliKernel', function () use ($binMarkoPath) {
    $content = file_get_contents($binMarkoPath);

    expect($content)->toContain('use Marko\Cli\CliKernel')
        ->and($content)->toContain('new CliKernel')
        ->and($content)->toContain('projectFinder: $projectFinder');
});

it('passes argv to kernel run method', function () use ($binMarkoPath) {
    $content = file_get_contents($binMarkoPath);

    expect($content)->toContain('->run($argv)');
});

it('exits with code returned from kernel', function () use ($binMarkoPath) {
    $content = file_get_contents($binMarkoPath);

    expect($content)->toContain('exit((new CliKernel(')
        ->and($content)->toContain('))->run($argv));');
});

it('loads the project autoloader when a project root is found', function () use ($binMarkoPath) {
    $content = file_get_contents($binMarkoPath);

    expect($content)->toContain('use Marko\Cli\ProjectFinder')
        ->and($content)->toContain('$projectFinder = new ProjectFinder()')
        ->and($content)->toContain('$projectFinder->find()')
        ->and($content)->toContain('require_once "{$projectRoot}/vendor/autoload.php"');
});

it('handles uncaught exceptions gracefully', function () use ($binMarkoPath) {
    $content = file_get_contents($binMarkoPath);

    // Should have try-catch around main logic
    expect($content)->toContain('try')
        ->and($content)->toContain('catch')
        ->and($content)->toContain('Throwable');
});

it('displays error message on failure', function () use ($binMarkoPath) {
    $content = file_get_contents($binMarkoPath);

    // Should write error to STDERR
    expect($content)->toContain('STDERR')
        ->and($content)->toContain('$e->getMessage()');
});

it('prints the suggestion when the binary fails with a CLI exception', function () use ($binMarkoPath) {
    $content = file_get_contents($binMarkoPath);

    expect($content)->toContain('use Marko\Cli\Exceptions\CliException')
        ->and($content)->toContain('$e instanceof CliException')
        ->and($content)->toContain('$e->getContext()')
        ->and($content)->toContain('$e->getSuggestion()');
});

it('returns exit code 1 on unhandled error', function () use ($binMarkoPath) {
    $content = file_get_contents($binMarkoPath);

    // Should exit(1) in catch block
    expect($content)->toContain('exit(1)');
});

/**
 * Runs the binary in a temporary project that links this repository's cli and core
 * packages, directly or through a Composer-style proxy, and returns what it loaded.
 *
 * @return array{files: array<int, string>, routingFound: bool, project: string, output: string}
 */
function runBinMarko(
    bool $throughProxy,
): array {
    static $results = [];

    if (isset($results[(int) $throughProxy])) {
        return $results[(int) $throughProxy];
    }

    $repository = dirname(__DIR__, 3);
    $base = realpath(sys_get_temp_dir()) . '/bin-marko-' . bin2hex(random_bytes(8));
    $project = $base . '/project';

    mkdir($project . '/vendor/bin', 0777, true);
    mkdir($project . '/vendor/marko', 0777, true);
    symlink($repository . '/packages/cli', $project . '/vendor/marko/cli');
    symlink($repository . '/packages/core', $project . '/vendor/marko/core');

    file_put_contents($project . '/vendor/autoload.php', <<<'PHP'
        <?php

        spl_autoload_register(function (string $class): void {
            foreach (['Marko\\Cli\\' => 'cli', 'Marko\\Core\\' => 'core'] as $prefix => $package) {
                if (str_starts_with($class, $prefix)) {
                    $file = __DIR__ . '/marko/' . $package . '/src/'
                        . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

                    if (is_file($file)) {
                        require $file;
                    }
                }
            }
        });
        PHP);

    file_put_contents($project . '/vendor/bin/marko', <<<'PHP'
        #!/usr/bin/env php
        <?php

        $GLOBALS['_composer_autoload_path'] = __DIR__ . '/../autoload.php';

        include __DIR__ . '/../marko/cli/bin/marko';
        PHP);

    file_put_contents($base . '/report.php', <<<'PHP'
        <?php

        register_shutdown_function(function (): void {
            file_put_contents(
                getenv('BIN_MARKO_REPORT'),
                json_encode([
                    'files' => get_included_files(),
                    'routingFound' => class_exists('Marko\\Routing\\RouteCollection'),
                ]),
            );
        });
        PHP);

    $environment = array_filter(
        getenv(),
        fn (string $name): bool => !preg_match('/^(PARATEST|TEST_TOKEN|UNIQUE_TEST_TOKEN|PEST_PARALLEL)/', $name),
        ARRAY_FILTER_USE_KEY,
    );
    $environment['BIN_MARKO_REPORT'] = $base . '/report.json';

    $binary = $throughProxy ? $project . '/vendor/bin/marko' : $repository . '/packages/cli/bin/marko';

    $process = proc_open(
        [
            PHP_BINARY,
            '-d',
            'memory_limit=512M',
            '-d',
            'auto_prepend_file=' . $base . '/report.php',
            $binary,
            'list',
        ],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $project,
        $environment,
    );
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    proc_close($process);

    $report = json_decode(file_get_contents($base . '/report.json'), true, flags: JSON_THROW_ON_ERROR);

    removeBinMarkoTree($base);

    return $results[(int) $throughProxy] = [
        'files' => $report['files'],
        'routingFound' => $report['routingFound'],
        'project' => $project,
        'output' => $output,
    ];
}

function removeBinMarkoTree(
    string $path,
): void {
    if (
        is_link($path)
        || is_file($path)
    ) {
        unlink($path);

        return;
    }

    foreach (array_diff(scandir($path), ['.', '..']) as $entry) {
        removeBinMarkoTree($path . '/' . $entry);
    }

    rmdir($path);
}

it('loads only the autoloader of the project when Composer names it', function (): void {
    $run = runBinMarko(throughProxy: true);
    $repositoryAutoloader = realpath(dirname(__DIR__, 3) . '/vendor/autoload.php');

    expect(in_array($run['project'] . '/vendor/autoload.php', $run['files'], true))->toBeTrue($run['output'])
        ->and(in_array($repositoryAutoloader, $run['files'], true))->toBeFalse($run['output']);
});

it('does not find a class of a package the project does not have', function (): void {
    $run = runBinMarko(throughProxy: true);

    expect($run['routingFound'])->toBeFalse($run['output']);
});

it('finds an autoloader when started without Composer\'s proxy', function (): void {
    $run = runBinMarko(throughProxy: false);
    $repositoryAutoloader = realpath(dirname(__DIR__, 3) . '/vendor/autoload.php');

    expect(in_array($repositoryAutoloader, $run['files'], true))->toBeTrue($run['output']);
});
