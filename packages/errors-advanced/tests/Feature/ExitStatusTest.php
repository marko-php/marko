<?php

declare(strict_types=1);

namespace Marko\ErrorsAdvanced\Tests\Feature;

use PHPUnit\Framework\Assert;

/**
 * Build a project with the packages errors-advanced needs linked into vendor/marko/*, and an app
 * module, so the real module.php files run in the child process.
 *
 * @param string|null $moduleFile Source of the app module.php
 */
function exitStatusAdvancedProject(
    ?string $moduleFile = null,
): string {
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-errors-advanced-exit-' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/app/shop", 0755, true);

    foreach (['core', 'clock', 'errors', 'errors-simple', 'errors-advanced'] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents(
        "$base/app/shop/composer.json",
        json_encode([
            'name' => 'app/shop',
            'extra' => ['marko' => ['module' => true]],
        ], JSON_THROW_ON_ERROR),
    );

    if ($moduleFile !== null) {
        file_put_contents("$base/app/shop/module.php", $moduleFile);
    }

    return $base;
}

/**
 * Boot the project in a process of its own, run the given code and return how it ended.
 *
 * @param string $code PHP statements run after Application::boot(), as $app
 * @return array{status: int, stdout: string, stderr: string}
 */
function exitStatusAdvancedRun(
    string $base,
    string $code,
): array {
    $script = "$base/script.php";
    $autoload = var_export(dirname(__DIR__, 4) . '/vendor/autoload.php', true);

    file_put_contents(
        $script,
        "<?php\n\ndeclare(strict_types=1);\n\nrequire $autoload;\n\n"
        . "\$app = Marko\\Core\\Application::boot(__DIR__);\n\n$code\n",
    );

    $removed = [
        'MARKO_ENV',
        'DISCOVERY_CACHE_ENABLED',
        'DISCOVERY_CACHE_PATH',
        'PARATEST',
        'TEST_TOKEN',
        'UNIQUE_TEST_TOKEN',
    ];
    $environment = [];

    foreach (getenv() as $name => $value) {
        if (
            in_array($name, $removed, true)
            || str_starts_with($name, 'PEST_PARALLEL')
        ) {
            continue;
        }

        $environment[$name] = $value;
    }

    $environment['APP_ENV'] = 'local';

    $process = proc_open(
        [PHP_BINARY, $script],
        [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', "$base/stdout.txt", 'w'],
            2 => ['file', "$base/stderr.txt", 'w'],
        ],
        $pipes,
        $base,
        $environment,
    );

    return [
        'status' => proc_close($process),
        'stdout' => (string) file_get_contents("$base/stdout.txt"),
        'stderr' => (string) file_get_contents("$base/stderr.txt"),
    ];
}

/**
 * Check how a child process ended. A failure message carries everything the child printed.
 *
 * @param array{status: int, stdout: string, stderr: string} $run
 * @param array<int, string> $stdoutContains
 * @param array<int, string> $stderrContains
 */
function exitStatusAdvancedAssert(
    array $run,
    ?int $status,
    array $stdoutContains,
    array $stderrContains = [],
): void {
    $report = "exit status {$run['status']}\nstdout:\n{$run['stdout']}\nstderr:\n{$run['stderr']}";

    if ($status !== null) {
        Assert::assertSame($status, $run['status'], $report);
    }

    foreach ($stdoutContains as $expected) {
        Assert::assertStringContainsString($expected, $run['stdout'], $report);
    }

    foreach ($stderrContains as $expected) {
        Assert::assertStringContainsString($expected, $run['stderr'], $report);
    }
}

/**
 * The entry a notice, warning or deprecation raised by trigger_error() leaves in the child's STDERR.
 */
function exitStatusAdvancedEntry(
    string $base,
    string $label,
    string $message,
): string {
    $script = (string) realpath("$base/script.php");
    $lines = file($script, FILE_IGNORE_NEW_LINES) ?: [];
    $line = array_find_key($lines, fn (string $text): bool => str_contains($text, "'$message'")) + 1;

    return "[$label] $message in $script:$line";
}

/**
 * Delete a project built by exitStatusAdvancedProject(). Symlinks are unlinked, never followed.
 */
function exitStatusAdvancedCleanup(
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
            exitStatusAdvancedCleanup("$path/$item");
        }
    }

    rmdir($path);
}

describe('errors-advanced exit status', function (): void {
    beforeEach(function (): void {
        $this->base = null;
    });

    afterEach(function (): void {
        if ($this->base !== null) {
            exitStatusAdvancedCleanup($this->base);
        }
    });

    it('exits with status 255 after an uncaught exception on the command line', function (): void {
        $this->base = exitStatusAdvancedProject();

        $run = exitStatusAdvancedRun($this->base, "throw new RuntimeException('import failed');");

        exitStatusAdvancedAssert($run, 255, ['import failed']);
    });

    it('still prints the error', function (): void {
        $this->base = exitStatusAdvancedProject();

        $run = exitStatusAdvancedRun($this->base, "throw new RuntimeException('import failed');");

        exitStatusAdvancedAssert($run, null, ['RuntimeException', 'import failed', 'script.php']);
    });

    it('runs shutdown functions after an uncaught exception', function (): void {
        $this->base = exitStatusAdvancedProject();

        $run = exitStatusAdvancedRun($this->base, <<<'PHP'
            register_shutdown_function(function (): void {
                echo strtoupper('shutdown ran');
            });

            throw new RuntimeException('import failed');
            PHP);

        exitStatusAdvancedAssert($run, null, ['import failed', 'SHUTDOWN RAN']);
    });

    it('does not end the process when handle() is called directly', function (): void {
        $this->base = exitStatusAdvancedProject();

        $run = exitStatusAdvancedRun($this->base, <<<'PHP'
            $handler = $app->container->get(Marko\Errors\Contracts\ErrorHandlerInterface::class);
            $handler->handle(Marko\Errors\ErrorReport::fromThrowable(
                new RuntimeException('import failed'),
                Marko\Errors\Severity::Error,
                new DateTimeImmutable(),
            ));

            echo strtoupper('after handle');
            PHP);

        exitStatusAdvancedAssert($run, 0, ['import failed', 'AFTER HANDLE']);
    });

    it('does not end a loop that reports caught exceptions with handleException()', function (): void {
        $this->base = exitStatusAdvancedProject();

        $run = exitStatusAdvancedRun($this->base, <<<'PHP'
            $handler = $app->container->get(Marko\Errors\Contracts\ErrorHandlerInterface::class);

            foreach (['first', 'second'] as $job) {
                try {
                    throw new RuntimeException("$job job failed");
                } catch (RuntimeException $exception) {
                    $handler->handleException($exception);
                }
            }

            echo strtoupper('loop finished');
            PHP);

        exitStatusAdvancedAssert($run, 0, ['first job failed', 'second job failed', 'LOOP FINISHED']);
    });

    it('does not change the exit status of a web request', function (): void {
        $this->base = exitStatusAdvancedProject(<<<'PHP'
            <?php

            declare(strict_types=1);

            return [
                'arguments' => [
                    Marko\ErrorsSimple\Environment::class => ['sapi' => 'fpm-fcgi'],
                ],
            ];
            PHP);

        $run = exitStatusAdvancedRun($this->base, "throw new RuntimeException('import failed');");

        exitStatusAdvancedAssert($run, 0, ['import failed']);
    });
});

describe('errors-advanced command line notices', function (): void {
    beforeEach(function (): void {
        $this->base = null;
    });

    afterEach(function (): void {
        if ($this->base !== null) {
            exitStatusAdvancedCleanup($this->base);
        }
    });

    it('prints a notice on the command line and continues', function (): void {
        $this->base = exitStatusAdvancedProject();

        $run = exitStatusAdvancedRun($this->base, <<<'CHILD'
            error_reporting(E_ALL);
            trigger_error('cache is cold', E_USER_NOTICE);

            echo strtoupper('script continued');
            CHILD);

        exitStatusAdvancedAssert(
            $run,
            0,
            ['SCRIPT CONTINUED'],
            [exitStatusAdvancedEntry($this->base, 'Notice', 'cache is cold')],
        );
    });

    it('prints a deprecation and a warning on the command line and continues', function (): void {
        $this->base = exitStatusAdvancedProject();

        $run = exitStatusAdvancedRun($this->base, <<<'CHILD'
            error_reporting(E_ALL);
            trigger_error('old api', E_USER_DEPRECATED);
            trigger_error('disk is slow', E_USER_WARNING);

            echo strtoupper('script continued');
            CHILD);

        exitStatusAdvancedAssert(
            $run,
            0,
            ['SCRIPT CONTINUED'],
            [
                exitStatusAdvancedEntry($this->base, 'Deprecated', 'old api'),
                exitStatusAdvancedEntry($this->base, 'Warning', 'disk is slow'),
            ],
        );
    });
});
