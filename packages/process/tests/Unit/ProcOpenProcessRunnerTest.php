<?php

declare(strict_types=1);

use Marko\Process\Exceptions\ProcessException;
use Marko\Process\ProcOpenProcessRunner;

it('captures stdout, stderr and the exit code', function (): void {
    $command = [PHP_BINARY, '-r', 'fwrite(STDOUT, "out"); fwrite(STDERR, "err"); exit(3);'];

    $result = new ProcOpenProcessRunner()->run($command);

    expect($result->stdout)->toBe('out')
        ->and($result->stderr)->toBe('err')
        ->and($result->exitCode)->toBe(3)
        ->and($result->timedOut)->toBeFalse()
        ->and($result->command)->toBe($command);
});

it('does not deadlock on large output on both pipes while writing large input', function (): void {
    $megabyte = 1024 * 1024;
    $script = '$o = str_repeat("o", ' . $megabyte . '); $e = str_repeat("e", ' . $megabyte . ');'
        . 'fwrite(STDOUT, $o); fwrite(STDERR, $e); fwrite(STDOUT, (string) strlen(stream_get_contents(STDIN)));';

    $result = new ProcOpenProcessRunner()->run([PHP_BINARY, '-r', $script], input: str_repeat('i', $megabyte));

    expect($result->stdout)->toBe(str_repeat('o', $megabyte) . $megabyte)
        ->and($result->stderr)->toBe(str_repeat('e', $megabyte));
});

it('passes arguments verbatim without a shell', function (): void {
    $directory = sys_get_temp_dir() . '/process test ' . bin2hex(random_bytes(8));
    mkdir($directory);
    $executable = $directory . '/print args.sh';
    file_put_contents($executable, "#!/bin/sh\nprintf '%s\\n' \"\$@\"\n");
    chmod($executable, 0755);
    $arguments = ['two words', 'it\'s "quoted"', '$HOME', 'a;b', '*'];

    $result = new ProcOpenProcessRunner()->run([$executable, ...$arguments]);

    unlink($executable);
    rmdir($directory);

    expect($result->stdout)->toBe(implode("\n", $arguments) . "\n");
});

it('gives the command its input and closes stdin', function (): void {
    $runner = new ProcOpenProcessRunner();
    $echo = [PHP_BINARY, '-r', 'fwrite(STDOUT, stream_get_contents(STDIN));'];
    $exitWithoutReading = [PHP_BINARY, '-r', 'fclose(STDIN); usleep(300000);'];

    expect($runner->run($echo, input: 'some input')->stdout)->toBe('some input')
        ->and($runner->run($echo)->stdout)->toBe('')
        ->and($runner->run($exitWithoutReading, input: str_repeat('i', 4 * 1024 * 1024))->exitCode)->toBe(0);
});

it('runs in the given working directory with the given environment added', function (): void {
    $directory = realpath(sys_get_temp_dir());
    putenv('PROCESS_TEST_CURRENT=current');
    putenv('PROCESS_TEST_KEPT=kept');
    $script = 'foreach (["PROCESS_TEST_ADDED", "PROCESS_TEST_CURRENT", "PROCESS_TEST_EMPTY", "PROCESS_TEST_KEPT"] as $name) {'
        . 'fwrite(STDOUT, $name . "=" . var_export(getenv($name), true) . "\n");} fwrite(STDOUT, getcwd());';

    $result = new ProcOpenProcessRunner()->run(
        [PHP_BINARY, '-r', $script],
        workingDirectory: $directory,
        env: ['PROCESS_TEST_ADDED' => 'added', 'PROCESS_TEST_CURRENT' => 'override', 'PROCESS_TEST_EMPTY' => ''],
    );

    putenv('PROCESS_TEST_CURRENT');
    putenv('PROCESS_TEST_KEPT');

    expect($result->stdout)->toBe(
        "PROCESS_TEST_ADDED='added'\nPROCESS_TEST_CURRENT='override'\nPROCESS_TEST_EMPTY=''\nPROCESS_TEST_KEPT='kept'\n" . $directory,
    );
});

it(
    'throws when the command cannot start',
    function (string $executable, string $workingDirectory, array $expected): void {
        $directory = sys_get_temp_dir() . '/process-start-' . bin2hex(random_bytes(8));
        mkdir($directory);
        file_put_contents($directory . '/plain.txt', 'text');
        file_put_contents($directory . '/no-interpreter.sh', "#!/no/such/interpreter\n");
        chmod($directory . '/no-interpreter.sh', 0755);
        $command = [str_replace('{dir}', $directory, $executable)];
        $workingDirectory = str_replace('{dir}', $directory, $workingDirectory);

        try {
            new ProcOpenProcessRunner()->run(
                $command,
                workingDirectory: $workingDirectory === '' ? null : $workingDirectory,
            );
            $message = 'no exception';
        } catch (ProcessException $exception) {
            $message = $exception->getMessage();
        } finally {
            unlink($directory . '/plain.txt');
            unlink($directory . '/no-interpreter.sh');
            rmdir($directory);
        }

        foreach ($expected as $part) {
            expect($message)->toContain(str_replace('{dir}', $directory, $part));
        }
    },
)->with([
    'missing executable by name' => ['no-such-executable-xyz', '', ["'no-such-executable-xyz' was not found in the PATH"]],
    'missing executable by path' => ['{dir}/missing', '', ["'{dir}/missing' does not exist"]],
    'not executable' => ['{dir}/plain.txt', '', ["'{dir}/plain.txt' cannot be run", 'Permission denied']],
    'script with a missing interpreter' => ['{dir}/no-interpreter.sh', '', ["interpreter named in the first line of '{dir}/no-interpreter.sh'"]],
    'missing working directory' => ['php', '{dir}/missing-directory', ["working directory '{dir}/missing-directory' does not exist"]],
]);

it('waits for a command that closed its output', function (): void {
    $script = 'fclose(STDOUT); fclose(STDERR); usleep(300000); exit(7);';

    $result = new ProcOpenProcessRunner()->run([PHP_BINARY, '-r', $script]);

    expect($result->exitCode)->toBe(7);
});

it(
    'returns when the command exits although a background process keeps the pipes open',
    function (string $background): void {
        $result = new ProcOpenProcessRunner()->run(['sh', '-c', $background . ' & echo $!']);

        // A writer that is still running is ended here, only when the pid read from the output is a real one
        // (an empty output would be pid 0 and signal the test run itself). Without the limit on what is read
        // after the exit, the runner would have taken all of its output (more than 100 MB) instead of about a megabyte.
        processEndStarted(processStartTimes([(int) trim($result->stdout)]));

        expect($result->exitCode)->toBe(0)
            ->and(strlen($result->stderr))->toBeLessThan(30 * 1024 * 1024);
    },
)->with([
    'a silent one' => ['sleep 60'],
    'one that never stops writing' => ['(i=0; while [ $i -lt 2000000 ]; do echo xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx >&2; i=$((i+1)); done)'],
]);

it('reports 128 plus the signal number for a killed command', function (): void {
    $result = new ProcOpenProcessRunner()->run(['sh', '-c', 'kill -9 $$']);

    expect($result->exitCode)->toBe(137)
        ->and($result->successful())->toBeFalse();
});

it('keeps reading when a signal interrupts the wait', function (): void {
    $received = false;
    pcntl_async_signals(true);
    pcntl_signal(SIGALRM, function () use (&$received): void {
        $received = true;
    });
    pcntl_alarm(1);

    try {
        $result = new ProcOpenProcessRunner()->run([PHP_BINARY, '-r', 'usleep(1500000); fwrite(STDOUT, "done");']);
    } finally {
        pcntl_signal(SIGALRM, SIG_DFL);
    }

    expect($received)->toBeTrue()
        ->and($result->stdout)->toBe('done');
})->skip(!extension_loaded('pcntl'), 'Needs ext-pcntl to send a signal to the test itself');

it('ends the command when an exception leaves the wait', function (): void {
    $pidFile = sys_get_temp_dir() . '/process-pid-' . bin2hex(random_bytes(8));
    // Try again every second until the command has written its pid, then throw.
    pcntl_async_signals(true);
    pcntl_signal(SIGALRM, function () use ($pidFile): void {
        if (processPidsIn($pidFile) === []) {
            pcntl_alarm(1);

            return;
        }

        throw new RuntimeException('interrupted');
    });
    pcntl_alarm(1);
    $interrupted = false;

    try {
        new ProcOpenProcessRunner()->run(
            [PHP_BINARY, '-r', 'file_put_contents("' . $pidFile . '", getmypid() . "\n"); sleep(60);'],
        );
    } catch (RuntimeException) {
        $interrupted = true;
    } finally {
        pcntl_signal(SIGALRM, SIG_DFL);
    }

    $pids = processPidsIn($pidFile);
    $startTimes = processStartTimes($pids);
    $gone = processWaitUntil(fn (): bool => array_all($pids, processIsGone(?)));
    processEndStarted($startTimes);
    is_file($pidFile)
        && unlink($pidFile);

    expect($interrupted)->toBeTrue()
        ->and($pids)->toHaveCount(1)
        ->and($gone)->toBeTrue();
})->skip(!extension_loaded('pcntl'), 'Needs ext-pcntl to send a signal to the test itself');
