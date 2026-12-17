<?php

declare(strict_types=1);

use function Marko\Testing\Tests\newTemporaryDirectory;
use function Marko\Testing\Tests\removeTemporaryDirectories;
use function Marko\Testing\Tests\runFixtureProject;
use function Marko\Testing\Tests\workerDatabaseProject;

/**
 * Runs the fixture project tests/fixtures/parallel-project once for the file, with
 * `pest --parallel --processes=2`, on a sqlite project built here. Each spec of the fixture writes
 * the TEST_TOKEN of its worker and the database it got into one file of the records directory.
 *
 * @return array{base: string, exitCode: int, output: string, records: list<array{token: string, database: string}>}
 */
function runParallelFixtureProject(): array
{
    static $result = null;

    if ($result === null) {
        $base = workerDatabaseProject(
            fn (string $base): array => [
                'driver' => 'sqlite',
                'database' => "$base/storage/app.sqlite",
                'sqlite' => ['create_if_missing' => false],
            ],
        );
        $records = newTemporaryDirectory();
        $run = runFixtureProject(
            'parallel-project',
            [
                'MARKO_PARALLEL_FIXTURE_BASE' => $base,
                'MARKO_PARALLEL_FIXTURE_RECORDS' => $records,
            ],
            ['--parallel', '--processes=2'],
        );

        $result = [
            'base' => $base,
            ...$run,
            'records' => array_map(
                fn (string $file): array => json_decode(
                    (string) file_get_contents($file),
                    true,
                    flags: JSON_THROW_ON_ERROR,
                ),
                glob("$records/*.json") ?: [],
            ),
        ];
    }

    return $result;
}

afterAll(function (): void {
    removeTemporaryDirectories();
});

it('gives each parallel worker its own database', function (): void {
    ['base' => $base, 'exitCode' => $exitCode, 'output' => $output, 'records' => $records] = runParallelFixtureProject();

    $tokens = array_values(array_unique(array_column($records, 'token')));
    $databases = array_map(
        fn (string $token): string => "$base/storage/app_test_$token.sqlite",
        $tokens,
    );

    expect($exitCode)->toBe(0, $output)
        ->and($tokens)->toHaveCount(2, $output)
        ->and(array_unique(array_column($records, 'database')))->toHaveCount(2, $output)
        ->and(array_all(
            $records,
            fn (array $record): bool => $record['database'] === "$base/storage/app_test_{$record['token']}.sqlite",
        ))->toBeTrue($output)
        ->and(array_all($databases, file_exists(?)))->toBeTrue($output)
        ->and(file_exists("$base/storage/app.sqlite"))->toBeFalse($output);
})->issue(858);
