<?php

declare(strict_types=1);

use Marko\Process\Exceptions\ProcessException;
use Marko\Process\ProcOpenProcessRunner;
use Time\Duration;

function processPidFile(): string
{
    return sys_get_temp_dir() . '/process-pids-' . bin2hex(random_bytes(8));
}

it('stops a command that outlives its timeout and reports timedOut', function (): void {
    $result = new ProcOpenProcessRunner()->run(
        ['sh', '-c', 'echo before; sleep 10'],
        timeout: Duration::fromSeconds(1),
    );

    expect($result->timedOut)->toBeTrue()
        ->and($result->stdout)->toBe("before\n")
        ->and($result->exitCode)->toBe(143)
        ->and($result->successful())->toBeFalse();
});

it('ends every process the command started', function (): void {
    $pidFile = processPidFile();

    $run = processRunTree(
        new ProcOpenProcessRunner(),
        processShellTreeCommand($pidFile),
        $pidFile,
        Duration::fromSeconds(2),
    );

    expect($run['result']->timedOut)->toBeTrue()
        ->and($run['pids'])->toHaveCount(3)
        ->and($run['gone'])->toBeTrue();
});

it('kills a process tree that ignores SIGTERM after the grace period', function (): void {
    $pidFile = processPidFile();
    $ignoreTerm = 'trap "" TERM; ';

    $run = processRunTree(
        new ProcOpenProcessRunner(Duration::fromMilliseconds(300)),
        processShellTreeCommand($pidFile, $ignoreTerm, $ignoreTerm, lifetime: 20),
        $pidFile,
        Duration::fromSeconds(2),
    );

    expect($run['result']->timedOut)->toBeTrue()
        ->and($run['result']->exitCode)->toBe(137)
        ->and($run['pids'])->toHaveCount(3)
        ->and($run['gone'])->toBeTrue()
        ->and($run['seconds'])->toBeLessThan(10.0);
});

it('ends a grandchild whose parent exits on SIGTERM', function (): void {
    $pidFile = processPidFile();

    $run = processRunTree(
        new ProcOpenProcessRunner(Duration::fromMilliseconds(300)),
        processShellTreeCommand($pidFile, childPrefix: 'trap "" TERM; ', lifetime: 20),
        $pidFile,
        Duration::fromSeconds(2),
    );

    expect($run['result']->timedOut)->toBeTrue()
        ->and($run['pids'])->toHaveCount(3)
        ->and($run['gone'])->toBeTrue();
});

it('leaves no process behind when the command keeps starting new ones', function (): void {
    $pidFile = processPidFile();
    // The shell and its children ignore SIGTERM, so the loop goes on until the kill. Every process lives for
    // 20 seconds at most, and the loop ends after 400 rounds, so a test that fails cannot leave a mess.
    $script = 'trap "" TERM; i=0; while [ $i -lt 400 ]; do sleep 20 & echo $! >> "$1"; i=$((i+1)); sleep 0.01; done; wait';

    $run = processRunTree(
        new ProcOpenProcessRunner(Duration::fromMilliseconds(300)),
        ['sh', '-c', $script, 'sh', $pidFile],
        $pidFile,
        Duration::fromSeconds(2),
    );

    expect($run['result']->timedOut)->toBeTrue()
        ->and(count($run['pids']))->toBeGreaterThan(5)
        ->and($run['gone'])->toBeTrue();
});

it('keeps the output a command writes while it shuts down', function (): void {
    // The clean-up writes far more than a pipe holds, so it only finishes if the runner keeps reading. The loop
    // ends by itself after 30 seconds.
    $script = 'trap '
        . "'head -c 1000000 /dev/zero | tr \"\\000\" x; exit 0'"
        . ' TERM; echo started; i=0; while [ $i -lt 300 ]; do sleep 0.1; i=$((i+1)); done';

    $result = new ProcOpenProcessRunner(Duration::fromSeconds(5))->run(
        ['sh', '-c', $script],
        Duration::fromSeconds(2),
    );

    expect($result->timedOut)->toBeTrue()
        ->and($result->exitCode)->toBe(0)
        ->and($result->successful())->toBeFalse()
        ->and(strlen($result->stdout))->toBe(8 + 1_000_000);
});

it('leaves a command that finishes in time alone', function (): void {
    $result = new ProcOpenProcessRunner()->run(
        ['sh', '-c', 'sleep 0.3; echo done; exit 4'],
        Duration::fromSeconds(30),
    );

    expect($result->timedOut)->toBeFalse()
        ->and($result->stdout)->toBe("done\n")
        ->and($result->exitCode)->toBe(4);
});

it('applies the timeout to a command that closed its output', function (): void {
    $started = microtime(true);

    $result = new ProcOpenProcessRunner()->run(
        [PHP_BINARY, '-r', 'fclose(STDOUT); fclose(STDERR); sleep(10);'],
        Duration::fromSeconds(1),
    );

    expect($result->timedOut)->toBeTrue()
        ->and(microtime(true) - $started)->toBeLessThan(8.0);
});

it('ends the process tree when a signal handler throws', function (): void {
    $pidFile = processPidFile();
    $startTimes = [];
    // Try again every second until the command has started all of its processes, then throw.
    pcntl_async_signals(true);
    pcntl_signal(SIGALRM, function () use ($pidFile): void {
        if (count(processPidsIn($pidFile)) < 3) {
            pcntl_alarm(1);

            return;
        }

        throw new RuntimeException('interrupted');
    });
    pcntl_alarm(1);

    try {
        new ProcOpenProcessRunner()->run(processShellTreeCommand($pidFile, lifetime: 20));
        $interrupted = false;
    } catch (RuntimeException) {
        $interrupted = true;
    } finally {
        pcntl_signal(SIGALRM, SIG_DFL);
    }

    $pids = processPidsIn($pidFile);

    try {
        $startTimes = processStartTimes($pids);
        $gone = processWaitUntil(fn (): bool => array_all($pids, processIsGone(?)), 3.0);
    } finally {
        processEndStarted($startTimes);
        is_file($pidFile)
            && unlink($pidFile);
    }

    expect($interrupted)->toBeTrue()
        ->and($pids)->toHaveCount(3)
        ->and($gone)->toBeTrue();
})->skip(!extension_loaded('pcntl'), 'Needs ext-pcntl to send a signal to the test itself');

it('refuses a timeout without ext-posix', function (): void {
    $runner = new readonly class () extends ProcOpenProcessRunner
    {
        protected function hasPosix(): bool
        {
            return false;
        }
    };
    $marker = sys_get_temp_dir() . '/process-marker-' . bin2hex(random_bytes(8));

    try {
        $runner->run([PHP_BINARY, '-r', 'touch($argv[1]);', $marker], Duration::fromSeconds(5));
        $message = 'no exception';
    } catch (ProcessException $exception) {
        $message = $exception->getMessage();
    }

    $started = is_file($marker);
    $started
        && unlink($marker);

    expect($message)->toContain('posix')
        ->and($started)->toBeFalse();
});
