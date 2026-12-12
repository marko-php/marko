<?php

declare(strict_types=1);

it('types the collection results as lists for static analysis', function (): void {
    $root = dirname(__DIR__);
    $tempDirectory = sys_get_temp_dir() . '/marko-collection-types-' . bin2hex(random_bytes(8));
    mkdir($tempDirectory, 0o777, true);

    $environment = array_filter(
        getenv(),
        fn (string $name): bool => !in_array($name, ['PARATEST', 'TEST_TOKEN', 'UNIQUE_TEST_TOKEN'], true)
            && !str_starts_with($name, 'PEST_PARALLEL'),
        ARRAY_FILTER_USE_KEY,
    );
    $environment['TMPDIR'] = $tempDirectory;

    try {
        $process = proc_open(
            [
                PHP_BINARY,
                '-d',
                'memory_limit=2G',
                'vendor/bin/phpstan',
                'analyse',
                '-c',
                'tests/Fixtures/EntityCollectionTypes/phpstan.neon',
                '--no-progress',
                '--error-format=raw',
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
        $exitCode = proc_close($process);
    } finally {
        removeIntegrationProject($tempDirectory);
    }

    expect($exitCode)->toBe(0, $output);
});
