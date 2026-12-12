<?php

declare(strict_types=1);

/*
 * Functions that build a temporary project with Marko packages linked into
 * its vendor/marko/ directory, and run console commands against a booted
 * application. Shared by the integration-services harness and the
 * package-apps suite.
 */

use Marko\Core\Application;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Random\RandomException;

/**
 * Copy the fixture into a fresh temporary project and install the
 * monorepo packages into its vendor/marko/ directory as symlinks. Each test
 * gets its own copy, so generated files and storage never touch the repo.
 *
 * @throws RandomException|RuntimeException
 */
function buildIntegrationProject(
    ?string $fixturePath = null,
    array $modules = INTEGRATION_MODULES,
): string {
    $project = createIntegrationProject($modules);

    copyIntegrationDirectory($fixturePath ?? integrationFixturePath(), $project);

    return $project;
}

/**
 * Create an empty temporary project and link packages into its vendor/marko/
 * directory.
 *
 * @param list<string> $modules Package folder names under packages/
 * @param array<string, string> $links Extra packages: name => absolute directory
 * @throws RandomException|RuntimeException
 */
function createIntegrationProject(
    array $modules,
    array $links = [],
): string {
    $root = dirname(__DIR__, 2);
    $project = sys_get_temp_dir() . '/marko-integration/' . bin2hex(random_bytes(8));

    makeIntegrationDirectory($project);

    foreach ($modules as $module) {
        $target = "$root/packages/$module";

        if (!is_dir($target)) {
            throw new RuntimeException("The module list names '$module' but $target does not exist.");
        }

        makeIntegrationDirectory("$project/vendor/marko");
        symlink($target, "$project/vendor/marko/$module");
    }

    foreach ($links as $name => $target) {
        if (!is_dir($target)) {
            throw new RuntimeException("The link list names '$name' but $target does not exist.");
        }

        makeIntegrationDirectory("$project/vendor/marko");
        symlink($target, "$project/vendor/marko/$name");
    }

    // Class autoloading is borrowed from the monorepo; module discovery still
    // runs against this project's own vendor/marko/ links.
    makeIntegrationDirectory("$project/vendor");
    file_put_contents(
        "$project/vendor/autoload.php",
        "<?php\n\ndeclare(strict_types=1);\n\nreturn require " . var_export("$root/vendor/autoload.php", true) . ";\n",
    );

    makeIntegrationDirectory("$project/storage");

    return $project;
}

/**
 * @throws RuntimeException
 */
function copyIntegrationDirectory(
    string $source,
    string $destination,
): void {
    makeIntegrationDirectory($destination);

    foreach (scandir($source) ?: [] as $item) {
        if (
            $item === '.'
            || $item === '..'
        ) {
            continue;
        }

        $from = "$source/$item";
        $to = "$destination/$item";

        if (is_dir($from)) {
            copyIntegrationDirectory($from, $to);
        } elseif (!copy($from, $to)) {
            throw new RuntimeException("Could not copy fixture file $from to $to.");
        }
    }
}

/**
 * @throws RuntimeException
 */
function makeIntegrationDirectory(
    string $path,
): void {
    if (
        !is_dir($path)
        && !mkdir($path, 0777, true)
        && !is_dir($path)
    ) {
        throw new RuntimeException("Could not create directory $path.");
    }
}

/**
 * Delete a project built by createIntegrationProject() or
 * buildIntegrationProject(). Symlinks are unlinked, never followed, so the
 * monorepo packages are untouched.
 */
function removeIntegrationProject(
    string $path,
): void {
    if (
        is_link($path)
        || is_file($path)
    ) {
        unlink($path);

        return;
    }

    if (!is_dir($path)) {
        return;
    }

    foreach (scandir($path) ?: [] as $item) {
        if (
            $item !== '.'
            && $item !== '..'
        ) {
            removeIntegrationProject("$path/$item");
        }
    }

    rmdir($path);
}

/**
 * The Input a shell invocation `marko <command> <arguments...>` produces.
 * Input::getArguments() drops the script name and the command, so both
 * must lead the list or the first two arguments would be lost.
 *
 * @param list<string> $arguments
 */
function integrationCommandInput(
    string $command,
    array $arguments = [],
): Input {
    return new Input(['marko', $command, ...$arguments]);
}

/**
 * Run a console command through the application's real CommandRunner.
 *
 * @param list<string> $arguments
 * @return array{exitCode: int, output: string}
 * @throws Throwable
 */
function runIntegrationCommand(
    Application $app,
    string $command,
    array $arguments = [],
): array {
    $stream = fopen('php://memory', 'w+');

    if ($stream === false) {
        throw new RuntimeException('Could not open an in-memory output stream.');
    }

    $exitCode = $app->commandRunner->run($command, integrationCommandInput($command, $arguments), new Output($stream));
    rewind($stream);
    $output = (string) stream_get_contents($stream);
    fclose($stream);

    return ['exitCode' => $exitCode, 'output' => $output];
}
