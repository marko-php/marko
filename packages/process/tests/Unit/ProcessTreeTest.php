<?php

declare(strict_types=1);

use Marko\Process\Exceptions\ProcessException;
use Marko\Process\ScannedProcess;
use Marko\Process\Tests\ExitingProcProcessTree;
use Marko\Process\Tests\ExitingProcStreamWrapper;
use Marko\Process\Tests\ScriptedProcessTree;
use Time\Duration;

const SCRIPTED_ROOT = 500001;
const SCRIPTED_CHILD = 500002;

function scriptedProcess(
    int $pid,
    int $parentPid,
    string $startTime,
    string $state = 'S',
): ScannedProcess {
    return new ScannedProcess($pid, $parentPid, $state, $startTime);
}

/**
 * @return array<int, ScannedProcess>
 */
function scriptedRootAndChild(): array
{
    return ScriptedProcessTree::table(
        scriptedProcess(SCRIPTED_ROOT, 400000, 'A'),
        scriptedProcess(SCRIPTED_CHILD, SCRIPTED_ROOT, 'B'),
    );
}

/**
 * Scans the fake /proc and records every notice and warning that reaches the error handler.
 *
 * @return array{processes: array<int, ScannedProcess>, raised: list<string>}
 */
function scanExitingProc(): array
{
    $raised = [];
    stream_wrapper_register(ExitingProcStreamWrapper::SCHEME, ExitingProcStreamWrapper::class);
    set_error_handler(function (int $level, string $message) use (&$raised): bool {
        $raised[] = $message;

        return true;
    });

    try {
        $processes = new ExitingProcProcessTree(SCRIPTED_ROOT)->scanned();
    } finally {
        restore_error_handler();
        stream_wrapper_unregister(ExitingProcStreamWrapper::SCHEME);
    }

    return ['processes' => $processes, 'raised' => $raised];
}

it('leaves out a process whose stat file fails to read after it was opened', function (): void {
    ['processes' => $processes] = scanExitingProc();

    // The running process shows that the fake table was read.
    expect($processes)->toHaveKey(ExitingProcStreamWrapper::RUNNING_PID)
        ->not->toHaveKey(ExitingProcStreamWrapper::EXITING_PID);
});

it('raises no notice when a stat file fails to read after it was opened', function (): void {
    ['raised' => $raised] = scanExitingProc();

    expect($raised)->toBeEmpty();
});

it('still scans a process whose stat file reads normally', function (): void {
    ['processes' => $processes] = scanExitingProc();

    expect($processes[ExitingProcStreamWrapper::RUNNING_PID] ?? null)
        ->toEqual(scriptedProcess(ExitingProcStreamWrapper::RUNNING_PID, 1, '400000'));
});

it('does not signal a process that reuses a remembered pid', function (): void {
    $table = scriptedRootAndChild();
    // The child is gone, and another process, not below the root, has its pid now.
    $reused = ScriptedProcessTree::table(scriptedProcess(SCRIPTED_CHILD, 1, 'C'));
    $tree = new ScriptedProcessTree(SCRIPTED_ROOT, [$table, $table, $reused]);

    $tree->terminate();
    $signalsBefore = $tree->signals;
    $tree->kill();

    expect($tree->signalsTo(SCRIPTED_CHILD))->not->toBeEmpty()
        ->and($tree->signals)->toBe($signalsBefore);
});

it('throws and names the processes it could not end', function (): void {
    // Always shown as alive, like a process that is stuck in the kernel or belongs to another user.
    $table = scriptedRootAndChild();
    $tree = new ScriptedProcessTree(SCRIPTED_ROOT, [$table], Duration::fromMilliseconds(100));

    try {
        $tree->kill();
        $message = 'no exception';
    } catch (ProcessException $exception) {
        $message = $exception->getMessage();
    }

    expect($message)->toContain((string) SCRIPTED_ROOT)
        ->toContain((string) SCRIPTED_CHILD);
});

it('leaves nothing frozen when a scan fails after the first SIGSTOP', function (): void {
    $table = scriptedRootAndChild();
    $tree = new ScriptedProcessTree(
        SCRIPTED_ROOT,
        [$table, ProcessException::processTableUnreadable('scripted failure')],
    );

    try {
        $tree->terminate();
        $message = 'no exception';
    } catch (ProcessException $exception) {
        $message = $exception->getMessage();
    }

    $stop = PHP_OS_FAMILY === 'Linux' ? 19 : 17;

    expect($message)->toContain('scripted failure')
        ->and($tree->signalsTo(SCRIPTED_ROOT))->toBe([$stop, 9])
        ->and($tree->signalsTo(SCRIPTED_CHILD))->toBe([$stop, 9]);
});

it('throws when the process table cannot be read', function (): void {
    $tree = new ScriptedProcessTree(SCRIPTED_ROOT, [ProcessException::processTableUnreadable('ps is missing')]);

    try {
        $tree->terminate();
        $message = 'no exception';
    } catch (ProcessException $exception) {
        $message = $exception->getMessage();
    }

    expect($message)->toContain('ps is missing')
        ->and($tree->signals)->toBe([[SCRIPTED_ROOT, 9]]);
});

it('does not try again after it gave up', function (): void {
    $table = ScriptedProcessTree::table(scriptedProcess(SCRIPTED_ROOT, 400000, 'A'));
    $tree = new ScriptedProcessTree(SCRIPTED_ROOT, [$table], Duration::fromMilliseconds(50));

    try {
        $tree->kill();
    } catch (ProcessException) {
        // The first call gives up, as the test above shows.
    }

    $signalsBefore = count($tree->signals);
    $tree->kill();

    expect(count($tree->signals))->toBe($signalsBefore);
});
