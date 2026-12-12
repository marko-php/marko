<?php

declare(strict_types=1);

/*
 * Loaded by every test file of the package-apps suite. Test files load it with
 * require_once instead of a Composer autoload entry, so other worktrees that
 * merge this need no `composer dump-autoload`.
 */

use Marko\Core\Application;
use Marko\Tests\PackageApps\PackageCase;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\SkippedWithMessageException;
use Random\RandomException;

require_once dirname(__DIR__) . '/Support/app-project.php';
require_once __DIR__ . '/Support/PackageCase.php';
require_once __DIR__ . '/Support/PackageApp.php';

/**
 * Run a PHP file of the project in a process of its own, from the project
 * directory, which a running case has made the working directory. The process
 * inherits the environment, also what the harness or withIntegrationAppEnv()
 * set with putenv().
 *
 * For code that closes every output buffer, which PHPUnit notices when it is
 * the test runner's own buffer that was closed (the error handler of
 * marko/errors-simple, a streamed response).
 *
 * Both streams go to files in the project's storage/, so a full pipe cannot
 * block the script.
 *
 * @param string $script Path of the script, relative to the project
 * @return array{exitCode: int, stdout: string, stderr: string}
 * @throws RandomException|RuntimeException
 */
function runPackageAppScript(
    string $script,
): array {
    $project = getcwd();

    if ($project === false) {
        throw new RuntimeException('runPackageAppScript() runs inside a case, and there is no working directory.');
    }

    $token = bin2hex(random_bytes(8));
    $stdout = "$project/storage/script-$token.out";
    $stderr = "$project/storage/script-$token.err";
    $process = proc_open(
        [PHP_BINARY, $script],
        [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', $stdout, 'w'],
            2 => ['file', $stderr, 'w'],
        ],
        $pipes,
        $project,
    );

    if (!is_resource($process)) {
        throw new RuntimeException("Could not start a PHP process for $script.");
    }

    return [
        'exitCode' => proc_close($process),
        'stdout' => (string) file_get_contents($stdout),
        'stderr' => (string) file_get_contents($stderr),
    ];
}

/**
 * The `files` entries of an app module at app/package-app/: a composer.json
 * with a name, `extra.marko.module: true` and PSR-4 autoloading of src/, and
 * a module.php when given. Spread it into a case's files, next to the
 * module's classes:
 *
 *     files: [...packageAppModule('PackageApps\Cors\', $moduleFile), 'app/package-app/src/PingController.php' => ...]
 *
 * @param string $namespace PSR-4 namespace of src/, with the trailing backslash
 * @param string $moduleFile Contents of module.php, left out when empty
 * @return array<string, string>
 * @throws JsonException
 */
function packageAppModule(
    string $namespace,
    string $moduleFile = '',
): array {
    $files = [
        'app/package-app/composer.json' => json_encode(
            [
                'name' => 'app/package-app',
                'autoload' => ['psr-4' => [$namespace => 'src/']],
                'extra' => ['marko' => ['module' => true]],
            ],
            JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
        ),
    ];

    if ($moduleFile !== '') {
        $files['app/package-app/module.php'] = $moduleFile;
    }

    return $files;
}

/**
 * Skip a case whose package cannot be used without a PHP extension that is not
 * loaded. When the CI environment variable is set it fails instead, so CI can
 * never pass by skipping.
 *
 * @throws AssertionFailedError|SkippedWithMessageException
 */
function requirePackageExtension(
    string $package,
    PackageCase $case,
): void {
    if (
        $case->requiresExtension === null
        || extension_loaded($case->requiresExtension)
    ) {
        return;
    }

    $message = "marko/$package cannot be used without the PHP extension $case->requiresExtension, which is not loaded";

    if (getenv('CI') !== false) {
        Assert::fail("$message, and CI must not skip it");
    }

    Assert::markTestSkipped($message);
}

/**
 * Create the tables of the app's entities. `--generate` makes db:migrate write
 * the migrations outside development too, so a case needs no other environment.
 *
 * @throws Throwable
 */
function migratePackageApp(
    Application $app,
): void {
    $result = runIntegrationCommand($app, 'db:migrate', ['--generate', '--no-interaction']);

    Assert::assertSame(0, $result['exitCode'], "db:migrate failed:\n" . $result['output']);
}

/**
 * The dataset of the three checks: the name of every Cases/*.php file, keyed by
 * that name so --filter can pick one package. It holds names only. Pest builds
 * datasets when it loads a test file, also for an excluded group, so loading
 * the cases here would run every case file (and one broken file would stop
 * the whole run) in `composer test`.
 *
 * Pass it with ->with(packageCaseNames()). Registering it with dataset()
 * does not work: Pest limits a named dataset to the file that registers it.
 *
 * @return array<string, string>
 */
function packageCaseNames(): array
{
    $names = array_map(
        basename(?, '.php'),
        glob(__DIR__ . '/Cases/*.php') ?: [],
    );

    sort($names);

    return array_combine($names, $names);
}

/**
 * Load the case of one package. It uses require, not require_once: several
 * checks can run in one process, and the second require_once returns true.
 */
function loadPackageCase(
    string $name,
): PackageCase {
    return require __DIR__ . "/Cases/$name.php";
}
