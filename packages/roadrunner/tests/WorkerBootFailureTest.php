<?php

declare(strict_types=1);

namespace Marko\Roadrunner\Tests;

/**
 * Boots the worker against a fixture whose module throws from a function with a
 * #[SensitiveParameter] argument, in a child PHP started with the given
 * zend.exception_ignore_args. The child needs its own -d flags: ini_set in this
 * process does not reach it. Memoised, since several tests read the same run.
 *
 * @return array{stdout: string, stderr: string}
 */
function workerBootRun(
    string $ignoreArgs,
): array {
    static $runs = [];

    return $runs[$ignoreArgs] ??= workerBootRunUncached($ignoreArgs);
}

/**
 * @return array{stdout: string, stderr: string}
 */
function workerBootRunUncached(
    string $ignoreArgs,
): array {
    $fixtureRoot = sys_get_temp_dir() . '/marko-worker-boot-args-' . bin2hex(random_bytes(8));

    mkdir($fixtureRoot . '/vendor', 0755, true);
    mkdir($fixtureRoot . '/app/failing', 0755, true);
    mkdir($fixtureRoot . '/modules', 0755, true);

    file_put_contents(
        $fixtureRoot . '/vendor/autoload.php',
        "<?php\nrequire " . var_export(monorepoRootPath() . '/vendor/autoload.php', true) . ';' . "\n",
    );
    file_put_contents(
        $fixtureRoot . '/app/failing/composer.json',
        json_encode([
            'name' => 'fixture/failing-boot-args',
            'extra' => ['marko' => ['module' => true]],
        ], JSON_THROW_ON_ERROR),
    );
    file_put_contents(
        $fixtureRoot . '/app/failing/module.php',
        "<?php\nif (!function_exists('workerBootFailWith')) {\n"
            . '    function workerBootFailWith(#[\\SensitiveParameter] string $password, string $visible): never'
            . " { throw new \\RuntimeException('boot failed'); }\n}\n"
            . "return ['boot' => function () { workerBootFailWith('sens-pw-4711', 'plain-arg-0815'); }];\n",
    );

    $environment = array_filter(
        array_merge($_ENV, ['MARKO_BASE_PATH' => $fixtureRoot]),
        static fn (string $name): bool => !in_array($name, ['PARATEST', 'TEST_TOKEN', 'UNIQUE_TEST_TOKEN'], true)
            && !str_starts_with($name, 'PEST_PARALLEL'),
        ARRAY_FILTER_USE_KEY,
    );

    $process = proc_open(
        [
            PHP_BINARY,
            '-d', 'zend.exception_ignore_args=' . $ignoreArgs,
            '-d', 'zend.exception_string_param_max_len=15',
            dirname(__DIR__) . '/worker.php',
        ],
        [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ],
        $pipes,
        null,
        $environment,
    );

    try {
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        return ['stdout' => $stdout, 'stderr' => $stderr];
    } finally {
        unlink($fixtureRoot . '/app/failing/module.php');
        unlink($fixtureRoot . '/app/failing/composer.json');
        rmdir($fixtureRoot . '/app/failing');
        rmdir($fixtureRoot . '/app');
        unlink($fixtureRoot . '/vendor/autoload.php');
        rmdir($fixtureRoot . '/vendor');
        rmdir($fixtureRoot . '/modules');
        rmdir($fixtureRoot);
    }
}

describe('worker.php', function (): void {
    it('exits with a loud error when the application fails to boot', function (): void {
        $fixtureRoot = sys_get_temp_dir() . '/marko-worker-boot-failure-' . bin2hex(random_bytes(8));
        $failureMessage = 'simulated boot failure for worker boot test ' . bin2hex(random_bytes(4));

        mkdir($fixtureRoot . '/vendor', 0755, true);
        mkdir($fixtureRoot . '/app/failing', 0755, true);
        mkdir($fixtureRoot . '/modules', 0755, true);

        // Delegates to this monorepo's real autoloader — everything about
        // this fixture except the failing module's boot callback is real.
        $realAutoload = monorepoRootPath() . '/vendor/autoload.php';
        file_put_contents(
            $fixtureRoot . '/vendor/autoload.php',
            "<?php\nrequire " . var_export($realAutoload, true) . ';' . "\n",
        );

        file_put_contents(
            $fixtureRoot . '/app/failing/composer.json',
            json_encode([
                'name' => 'fixture/failing-boot',
                'extra' => ['marko' => ['module' => true]],
            ], JSON_THROW_ON_ERROR),
        );
        file_put_contents(
            $fixtureRoot . '/app/failing/module.php',
            "<?php\nreturn ['boot' => function () { throw new \\RuntimeException("
                . var_export($failureMessage, true) . '); }];' . "\n",
        );

        $workerScript = dirname(__DIR__) . '/worker.php';

        $process = proc_open(
            [PHP_BINARY, $workerScript],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            null,
            array_merge($_ENV, ['MARKO_BASE_PATH' => $fixtureRoot]),
        );

        try {
            fclose($pipes[0]);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($process);

            expect($exitCode)->not->toBe(0)
                ->and($stdout)->toBe('')
                ->and($stderr)->toContain($failureMessage);
        } finally {
            unlink($fixtureRoot . '/app/failing/module.php');
            unlink($fixtureRoot . '/app/failing/composer.json');
            rmdir($fixtureRoot . '/app/failing');
            rmdir($fixtureRoot . '/app');
            unlink($fixtureRoot . '/vendor/autoload.php');
            rmdir($fixtureRoot . '/vendor');
            rmdir($fixtureRoot . '/modules');
            rmdir($fixtureRoot);
        }
    });

    it('prints worker boot failure call arguments when php.ini allows them', function (): void {
        $run = workerBootRun('0');

        expect(str_contains($run['stderr'], 'Marko application failed to boot: RuntimeException: boot failed'))
            ->toBeTrue($run['stderr'])
            ->and(str_contains($run['stderr'], "'plain-arg-0815'"))->toBeTrue($run['stderr'])
            ->and($run['stdout'])->toBe('');
    });

    it('masks a SensitiveParameter argument in the printed worker boot failure', function (): void {
        $run = workerBootRun('0');

        expect(str_contains($run['stderr'], "'plain-arg-0815'"))->toBeTrue($run['stderr'])
            ->and(str_contains($run['stderr'], 'SensitiveParameterValue'))->toBeTrue($run['stderr'])
            ->and(str_contains($run['stderr'], 'sens-pw-4711'))->toBeFalse($run['stderr']);
    });

    it('prints no worker boot failure call arguments when zend.exception_ignore_args is on', function (): void {
        $run = workerBootRun('1');

        expect(str_contains($run['stderr'], 'workerBootFailWith()'))->toBeTrue($run['stderr'])
            ->and(str_contains($run['stderr'], 'plain-arg-0815'))->toBeFalse($run['stderr'])
            ->and(str_contains($run['stderr'], 'SensitiveParameterValue'))->toBeFalse($run['stderr']);
    });
});
