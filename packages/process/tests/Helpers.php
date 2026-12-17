<?php

declare(strict_types=1);

use Marko\Core\Support\StreamContext;
use Marko\Process\ProcessResult;
use Marko\Process\ProcessRunnerInterface;
use Time\Duration;

// ---------------------------------------------------------------------------
// Shared process test helpers (loaded via composer autoload-dev.files)
// ---------------------------------------------------------------------------

if (!function_exists('processWaitUntil')) {
    /**
     * Poll a condition until it holds or the limit passes.
     *
     * Returns true as soon as the condition holds, false when the limit passes first. Tests assert on the
     * result instead of sleeping a fixed time and hoping the machine was fast.
     */
    function processWaitUntil(
        callable $condition,
        float $limitSeconds = 30.0,
        int $intervalMicros = 10_000,
    ): bool {
        $deadline = microtime(true) + $limitSeconds;

        while (true) {
            if ($condition()) {
                return true;
            }

            if (microtime(true) >= $deadline) {
                return false;
            }

            usleep($intervalMicros);
        }
    }
}

if (!function_exists('processPidsIn')) {
    /**
     * The pids a test command wrote to a file, one per line. Anything that is not a plain number above 1 is
     * ignored: a half-written line must never become pid 0, which would signal the whole process group of the test.
     *
     * @return list<int>
     */
    function processPidsIn(
        string $file,
    ): array {
        $content = is_file($file) ? (string) file_get_contents($file) : '';
        $pids = [];

        foreach (explode("\n", $content) as $line) {
            if (
                ctype_digit($line)
                && (int) $line > 1
            ) {
                $pids[] = (int) $line;
            }
        }

        return $pids;
    }
}

if (!function_exists('processStartTime')) {
    /**
     * When a process started, as a string that is only good for comparing; null when it does not exist.
     *
     * Together with the pid this identifies a process: a pid alone may belong to another process after a reuse.
     */
    function processStartTime(
        int $pid,
    ): ?string {
        if ($pid <= 1) {
            return null;
        }

        if (is_dir('/proc/self')) {
            $stat = is_file("/proc/$pid/stat") ? file_get_contents("/proc/$pid/stat") : false;

            return $stat === false
                ? null
                : (explode(' ', substr($stat, (int) strrpos($stat, ')') + 2))[19] ?? null);
        }

        $start = trim((string) shell_exec('ps -o lstart= -p ' . $pid . ' 2>/dev/null'));

        return $start === '' ? null : $start;
    }
}

if (!function_exists('processEndStarted')) {
    /**
     * Last resort of a test: SIGKILL the processes it started and that are still there. A process counts as
     * the same one only when pid and start time match what was seen when the test first knew the pid.
     *
     * @param array<int, string> $startTimes Start time by pid
     */
    function processEndStarted(
        array $startTimes,
    ): void {
        foreach ($startTimes as $pid => $startTime) {
            if (
                $pid > 1
                && $pid !== getmypid()
                && processStartTime($pid) === $startTime
            ) {
                posix_kill($pid, 9);
            }
        }
    }
}

if (!function_exists('processStartTimes')) {
    /**
     * @param list<int> $pids
     * @return array<int, string> Start time by pid, for the pids that exist
     */
    function processStartTimes(
        array $pids,
    ): array {
        $startTimes = [];

        foreach ($pids as $pid) {
            $startTime = processStartTime($pid);

            if ($startTime !== null) {
                $startTimes[$pid] = $startTime;
            }
        }

        return $startTimes;
    }
}

if (!function_exists('processShellTreeCommand')) {
    /**
     * A shell, its child shell and a sleeping grandchild; each writes its pid to the file. All end by themselves
     * after a minute, so that a test that fails cannot leave them running. That is longer than processWaitUntil()
     * waits, so a process that was not ended is never mistaken for one that was.
     *
     * @return list<string>
     */
    function processShellTreeCommand(
        string $pidFile,
        string $rootPrefix = '',
        string $childPrefix = '',
    ): array {
        $child = $childPrefix . 'echo $$ >> "$1"; sleep 60 & echo $! >> "$1"; wait';

        return ['sh', '-c', $rootPrefix . "sh -c '$child' sh \"\$1\" & echo \$\$ >> \"\$1\"; wait", 'sh', $pidFile];
    }
}

if (!function_exists('processRunTree')) {
    /**
     * Run a command that writes the pids of its processes to a file and report what became of them. Whatever is
     * still there at the end is killed, so a failing test leaves nothing behind.
     *
     * @param list<string> $command Built with the pid file given here
     * @return array{result: ProcessResult, pids: list<int>, gone: bool, seconds: float}
     */
    function processRunTree(
        ProcessRunnerInterface $runner,
        array $command,
        string $pidFile,
        Duration $timeout,
    ): array {
        $startTimes = [];
        $started = microtime(true);

        try {
            $result = $runner->run($command, $timeout);
            $seconds = microtime(true) - $started;
            $pids = processPidsIn($pidFile);
            $startTimes = processStartTimes($pids);
            $gone = processWaitUntil(fn (): bool => array_all($pids, processIsGone(?)));
        } finally {
            processEndStarted($startTimes);
            is_file($pidFile)
                && unlink($pidFile);
        }

        return ['result' => $result, 'pids' => $pids, 'gone' => $gone, 'seconds' => $seconds];
    }
}

if (!function_exists('processIsGone')) {
    /**
     * Whether a process no longer exists. A zombie counts as gone: it is dead and only waits to be reaped.
     *
     * Reads /proc/<pid>/stat where /proc exists (the Linux images have no ps) and uses ps elsewhere.
     */
    function processIsGone(
        int $pid,
    ): bool {
        if (is_dir('/proc/self')) {
            $stat = file_get_contents("/proc/$pid/stat", context: StreamContext::silent());

            if ($stat === false) {
                return true;
            }

            // The state is the first field after the command name, which is in parentheses and may contain any character.
            $state = substr($stat, (int) strrpos($stat, ')') + 2, 1);

            return $state === 'Z'
                || $state === 'X';
        }

        $state = trim((string) shell_exec('ps -o stat= -p ' . $pid . ' 2>/dev/null'));

        return $state === ''
            || str_starts_with($state, 'Z');
    }
}
