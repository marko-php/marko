<?php

declare(strict_types=1);

use function Marko\Testing\Tests\removeTemporaryDirectories;
use function Marko\Testing\Tests\runFixtureProject;
use function Marko\Testing\Tests\workerDatabaseProject;

/**
 * Runs the fixture project tests/fixtures/refresh-project once for the file: its Pest.php calls
 * RefreshDatabase::perTest()->in('Feature') on a database project built here.
 *
 * @return array{exitCode: int, output: string}
 */
function runRefreshFixtureProject(): array
{
    static $result = null;

    $result ??= runFixtureProject(
        'refresh-project',
        [
            'MARKO_REFRESH_FIXTURE_BASE' => workerDatabaseProject(
                fn (string $base): array => [
                    'driver' => 'sqlite',
                    'database' => "$base/storage/app.sqlite",
                ],
            ),
        ],
    );

    return $result;
}

afterAll(function (): void {
    removeTemporaryDirectories();
});

it('applies to a directory when called from Pest.php', function (): void {
    ['exitCode' => $exitCode, 'output' => $output] = runRefreshFixtureProject();

    expect(str_contains($output, '2 passed'))->toBeTrue($output)
        ->and($exitCode)->toBe(0, $output);
});
