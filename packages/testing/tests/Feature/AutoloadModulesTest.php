<?php

declare(strict_types=1);

use function Marko\Testing\Tests\newTemporaryDirectory;
use function Marko\Testing\Tests\removeTemporaryDirectories;
use function Marko\Testing\Tests\runFixtureProject;

afterAll(function (): void {
    removeTemporaryDirectories();
});

/**
 * Run a fixture in a temporary project, which is Pest's root as in a user
 * project: its vendor/autoload.php loads the monorepo's autoloader, its vendor/bin/pest starts
 * the monorepo's Pest with that autoloader, its vendor/pest-plugins.json is the monorepo's
 * (Pest reads the plugin list next to vendor/bin), and app/, modules/ and tests/ link to the fixture.
 *
 * @param list<string> $arguments Further Pest arguments
 * @return array{exitCode: int, output: string}
 */
function runAutoloadProject(
    array $arguments = [],
    string $fixtureName = 'autoload-project',
): array {
    $fixture = dirname(__DIR__) . '/fixtures/' . $fixtureName;
    $monorepo = dirname(__DIR__, 4);
    $project = newTemporaryDirectory();

    mkdir("$project/vendor/bin", 0755, true);
    file_put_contents("$project/vendor/autoload.php", "<?php\n\nrequire '$monorepo/vendor/autoload.php';\n");
    file_put_contents($project . '/vendor/bin/pest', <<<PHP
        <?php

        \$GLOBALS['_composer_bin_dir'] = __DIR__;
        \$GLOBALS['_composer_autoload_path'] = dirname(__DIR__) . '/autoload.php';

        require '$monorepo/vendor/pestphp/pest/bin/pest';
        PHP);
    symlink("$monorepo/vendor/pest-plugins.json", "$project/vendor/pest-plugins.json");
    symlink("$fixture/app", "$project/app");
    symlink("$fixture/tests", "$project/tests");

    if (is_dir("$fixture/modules")) {
        symlink("$fixture/modules", "$project/modules");
    }

    return runFixtureProject($fixtureName, arguments: $arguments, workingDirectory: $project);
}

it('loads app classes in file-level code and datasets of a test file', function (): void {
    ['exitCode' => $exitCode, 'output' => $output] = runAutoloadProject();

    expect(str_contains($output, '2 passed'))->toBeTrue($output)
        ->and($exitCode)->toBe(0, $output);
});

it('loads app classes before setUp under pest parallel', function (): void {
    ['exitCode' => $exitCode, 'output' => $output] = runAutoloadProject(['--parallel', '--processes=2']);

    expect(str_contains($output, '2 passed'))->toBeTrue($output)
        ->and($exitCode)->toBe(0, $output);
});

it('reports a broken module when the run starts', function (): void {
    ['exitCode' => $exitCode, 'output' => $output] = runAutoloadProject(fixtureName: 'autoload-broken-project');

    expect(str_contains($output, "Invalid module manifest for 'broken': module.php must return an array"))
        ->toBeTrue($output)
        ->and(str_contains($output, 'never runs because the module is broken'))->toBeFalse($output)
        ->and($exitCode)->not->toBe(0);
});
