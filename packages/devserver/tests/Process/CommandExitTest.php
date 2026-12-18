<?php

declare(strict_types=1);

use Marko\DevServer\Process\CommandExit;

/**
 * Start a command and return once it has ended but is not yet collected.
 *
 * The command prints its pid first. pcntl_waitid() with WNOWAIT blocks until the
 * command is a zombie and leaves it uncollected, so no pause is needed.
 *
 * @param int|null $pid Set to the pid of the command
 * @return resource
 */
function startCommandThatEndedBeforeBeingAsked(
    string $script,
    ?int &$pid = null,
): mixed {
    $process = proc_open(['/bin/sh', '-c', 'echo $$; ' . $script], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
    $pid = (int) fgets($pipes[1]);
    pcntl_waitid(P_PID, $pid, $info, WEXITED | WNOWAIT);

    return $process;
}

/**
 * Run PHP code in a child process that ignores SIGCHLD, so the kernel collects
 * every child that ends and pcntl_waitpid() fails for it. Never set that signal
 * in the test process itself.
 */
function runInChildThatIgnoresSigchld(
    string $code,
): string {
    $classFile = dirname(__DIR__, 2) . '/src/Process/CommandExit.php';
    $child = 'pcntl_signal(SIGCHLD, SIG_IGN); require ' . var_export($classFile, true) . '; ' . $code;
    $environment = array_filter(
        getenv(),
        fn (string $name): bool => !in_array($name, ['PARATEST', 'TEST_TOKEN', 'UNIQUE_TEST_TOKEN'], true)
            && !str_starts_with($name, 'PEST_PARALLEL'),
        ARRAY_FILTER_USE_KEY,
    );

    $process = proc_open(
        [PHP_BINARY, '-r', $child],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        $environment,
    );
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    proc_close($process);

    return $output;
}

it('returns the exit code of a command that is still running when asked', function (): void {
    $process = proc_open(['/bin/sh', '-c', 'sleep 1; exit 7'], [0 => ['pipe', 'r']], $pipes);

    expect(new CommandExit()->wait($process))->toBe(7);
});

it('returns the exit code of a command that ended before it was asked', function (): void {
    $process = startCommandThatEndedBeforeBeingAsked('exit 7');

    expect(new CommandExit()->wait($process))->toBe(7);
});

it('returns exit code 126 of a command that ended before it was asked', function (): void {
    $process = startCommandThatEndedBeforeBeingAsked('exit 126');

    expect(new CommandExit()->wait($process))->toBe(126);
});

it('returns 128 plus the signal for a command that a signal ended before it was asked', function (): void {
    $process = startCommandThatEndedBeforeBeingAsked('kill -9 $$');

    expect(new CommandExit()->wait($process))->toBe(137);
});

it('returns no exit code when the status of a running command was collected elsewhere', function (): void {
    $output = runInChildThatIgnoresSigchld(
        '$process = proc_open(["/bin/sh", "-c", "sleep 1; exit 7"], [0 => ["pipe", "r"]], $pipes);'
        . ' var_export((new Marko\DevServer\Process\CommandExit())->wait($process));',
    );

    expect($output)->toBe('NULL');
});

it('returns no exit code when the status of an ended command was collected elsewhere', function (): void {
    $process = startCommandThatEndedBeforeBeingAsked('exit 7', $pid);
    pcntl_waitpid($pid, $ignored);

    expect(new CommandExit()->wait($process))->toBeNull();
});

it('returns 128 plus the signal for a command that a signal ends while it waits', function (): void {
    $process = proc_open(['/bin/sh', '-c', 'sleep 1; kill -9 $$'], [0 => ['pipe', 'r']], $pipes);

    expect(new CommandExit()->wait($process))->toBe(137);
});

it('records the exit code and returns it', function (): void {
    $process = startCommandThatEndedBeforeBeingAsked('exit 7');
    $statusFile = sys_get_temp_dir() . '/marko-command-exit-' . bin2hex(random_bytes(8));

    $returned = new CommandExit()->record($process, $statusFile);
    $recorded = file_get_contents($statusFile);
    unlink($statusFile);

    expect($returned)->toBe(7)
        ->and($recorded)->toBe('7');
});

it('records nothing and returns a failure when the exit code is unknown', function (): void {
    $process = startCommandThatEndedBeforeBeingAsked('exit 7', $pid);
    pcntl_waitpid($pid, $ignored);
    $statusFile = sys_get_temp_dir() . '/marko-command-exit-' . bin2hex(random_bytes(8));

    $returned = new CommandExit()->record($process, $statusFile);
    $written = file_exists($statusFile);

    expect($returned)->toBe(1)
        ->and($written)->toBeFalse();
});
