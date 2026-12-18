<?php

declare(strict_types=1);

/**
 * Asks PHPStan for its own configuration, once per file.
 *
 * @return array{parameters: array<string, mixed>|null, output: string}
 */
function phpstanConfiguration(): array
{
    static $result = null;

    if ($result !== null) {
        return $result;
    }

    $root = dirname(__DIR__);
    $environment = array_filter(
        getenv(),
        fn (string $name): bool => !in_array($name, ['PARATEST', 'TEST_TOKEN', 'UNIQUE_TEST_TOKEN'], true)
            && !str_starts_with($name, 'PEST_PARALLEL'),
        ARRAY_FILTER_USE_KEY,
    );

    $process = proc_open(
        [
            PHP_BINARY,
            '-d',
            'memory_limit=2G',
            'vendor/bin/phpstan',
            'dump-parameters',
            '--json',
            '-c',
            'phpstan.neon',
        ],
        [
            1 => ['pipe', 'w'],
            2 => ['redirect', 1],
        ],
        $pipes,
        $root,
        $environment,
    );

    if (!is_resource($process)) {
        throw new RuntimeException('Could not start phpstan');
    }

    $output = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($process);

    $parameters = json_decode($output, true);
    $result = [
        'parameters' => is_array($parameters) ? $parameters : null,
        'output' => $output,
    ];

    return $result;
}

/**
 * The src directory of every package, found without the glob phpstan-paths.php uses.
 *
 * @return list<string>
 */
function packageSourceDirectories(): array
{
    $packages = dirname(__DIR__) . '/packages';
    $directories = [];

    foreach (scandir($packages) as $name) {
        if (
            $name !== '.'
            && $name !== '..'
            && is_dir($packages . '/' . $name . '/src')
        ) {
            $directories[] = realpath($packages) . '/' . $name . '/src';
        }
    }

    sort($directories);

    return $directories;
}

it('analyses the src directory of every package', function (): void {
    $configuration = phpstanConfiguration();
    $paths = $configuration['parameters']['paths'] ?? [];
    sort($paths);

    expect($paths)->toBe(packageSourceDirectories(), $configuration['output']);
});

it('analyses at level 6', function (): void {
    $configuration = phpstanConfiguration();

    expect($configuration['parameters']['level'] ?? null)->toBe(6, $configuration['output']);
});
