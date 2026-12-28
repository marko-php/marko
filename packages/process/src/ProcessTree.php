<?php

declare(strict_types=1);

namespace Marko\Process;

use Marko\Core\Support\ErrorCapture;
use Marko\Core\Support\StreamContext;
use Marko\Process\Exceptions\ProcessException;
use StreamException;
use Throwable;
use Time\Duration;

/**
 * The command a runner started and every process it started in turn.
 *
 * The command shares our process group, so a group signal would hit ourselves. This class walks the process
 * table instead and signals the processes one by one.
 *
 * @internal
 */
class ProcessTree
{
    // The SIG* constants come from ext-pcntl, which FPM images do not have.
    private const int SIGTERM = 15;

    private const int SIGKILL = 9;

    private const int MAX_FREEZE_SCANS = 10;

    private const int RETRY_MICROSECONDS = 20_000;

    /** @var array<int, string> The start time of every process found in the tree, by pid */
    private array $remembered = [];

    private bool $scanned = false;

    private bool $abandoned = false;

    /** @var array<int, ScannedProcess> What the last scan showed alive */
    private array $lastAlive = [];

    private readonly Duration $killLimit;

    /**
     * @param ?Duration $killLimit How long kill() tries before it gives up, 5 seconds by default
     */
    public function __construct(
        private readonly int $rootPid,
        ?Duration $killLimit = null,
    ) {
        $this->killLimit = $killLimit ?? Duration::fromSeconds(5);
    }

    /**
     * @throws ProcessException
     */
    public function terminate(): void
    {
        foreach (array_keys($this->freeze()) as $pid) {
            $this->signal($pid, self::SIGTERM);
            $this->signal($pid, $this->continueSignal());
        }
    }

    /**
     * Whether any process of the tree is still alive.
     *
     * @throws ProcessException
     */
    public function refresh(): bool
    {
        return $this->scanAlive() !== [];
    }

    /**
     * SIGKILL the tree and repeat until a scan shows nothing left, for at most the kill limit.
     *
     * @throws ProcessException When something is still left, for example another user's process after sudo
     */
    public function kill(): void
    {
        // Once it has given up, the runner's clean-up after a failure must not wait for the limit a second time.
        if ($this->abandoned) {
            return;
        }

        $limit = Deadline::after($this->killLimit);

        do {
            $frozen = $this->freeze();

            // "Nothing is left" is decided from a scan, never from posix_kill($pid, 0), which succeeds on a zombie.
            if ($frozen === []) {
                return;
            }

            // A frozen process needs no SIGCONT after SIGKILL.
            foreach (array_keys($frozen) as $pid) {
                $this->signal($pid, self::SIGKILL);
            }

            usleep(self::RETRY_MICROSECONDS);
        } while (!$limit->hasPassed());

        $this->abandoned = true;

        throw ProcessException::processesLeft(array_keys($frozen));
    }

    /**
     * Stop the tree, so that no process can start another one while it is being signalled: scan again and stop
     * what is new, until a scan finds nothing new. A process that forks between a scan and its signal leaves a
     * child that nobody finds, because the parent dies and the child is re-parented.
     *
     * @return array<int, ScannedProcess> The processes that were stopped
     * @throws ProcessException
     */
    private function freeze(): array
    {
        $frozen = [];

        for ($scan = 0; $scan < self::MAX_FREEZE_SCANS; $scan++) {
            $new = array_diff_key($this->scanAlive(), $frozen);

            if ($new === []) {
                break;
            }

            foreach ($new as $pid => $process) {
                $this->signal($pid, $this->stopSignal());
                $frozen[$pid] = $process;
            }
        }

        return $frozen;
    }

    // SIGSTOP and SIGCONT have other numbers on Linux than on macOS and the BSDs.
    private function stopSignal(): int
    {
        return PHP_OS_FAMILY === 'Linux' ? 19 : 17;
    }

    private function continueSignal(): int
    {
        return PHP_OS_FAMILY === 'Linux' ? 18 : 19;
    }

    /**
     * Scan, remember every process that is new in the tree, and return the ones that are alive.
     *
     * @return array<int, ScannedProcess>
     * @throws ProcessException
     */
    private function scanAlive(): array
    {
        try {
            $processes = $this->scan();
        } catch (Throwable $exception) {
            $this->killLastKnown();

            throw $exception;
        }

        $this->remember($processes);
        $this->lastAlive = array_filter(
            $processes,
            fn (ScannedProcess $process): bool => $this->isRemembered($process)
                && !$process->isDead(),
        );

        return $this->lastAlive;
    }

    /**
     * Without a process table nothing can be told apart, and a frozen process would stay frozen: end what the
     * last scan showed, or only the root when there was none. Those were alive moments ago, and a frozen one
     * cannot have exited since.
     */
    private function killLastKnown(): void
    {
        $this->abandoned = true;
        $pids = $this->scanned ? array_keys($this->lastAlive) : [$this->rootPid];

        foreach ($pids as $pid) {
            $this->signal($pid, self::SIGKILL);
        }
    }

    /**
     * After its parent has died, a child is re-parented and no longer reachable from the root, so every process
     * found once is remembered. Pids are reused, so one is remembered with its start time.
     *
     * @param array<int, ScannedProcess> $processes
     */
    private function remember(
        array $processes,
    ): void {
        if (!$this->scanned) {
            $this->scanned = true;
            $root = $processes[$this->rootPid] ?? null;

            if ($root !== null) {
                $this->remembered[$root->pid] = $root->startTime;
            }
        }

        $children = [];

        foreach ($processes as $process) {
            $children[$process->parentPid][] = $process;
        }

        $queue = array_filter(
            $processes,
            fn (ScannedProcess $process): bool => $this->isRemembered($process)
                && !$process->isDead(),
        );

        while ($queue !== []) {
            $parent = array_pop($queue);

            foreach ($children[$parent->pid] ?? [] as $child) {
                if (
                    !$this->isRemembered($child)
                    && $child->pid > 1
                    && $child->pid !== getmypid()
                ) {
                    $this->remembered[$child->pid] = $child->startTime;
                    $queue[] = $child;
                }
            }
        }
    }

    private function isRemembered(
        ScannedProcess $process,
    ): bool {
        return ($this->remembered[$process->pid] ?? null) === $process->startTime;
    }

    /**
     * The process table, one row per process, by pid.
     *
     * @return array<int, ScannedProcess>
     * @throws ProcessException
     */
    protected function scan(): array
    {
        $processes = [];
        $directory = $this->procDirectory();

        foreach ($directory === null ? $this->readPs() : $this->readProc($directory) as $process) {
            $processes[$process->pid] = $process;
        }

        return $processes;
    }

    /**
     * Where the process table is mounted, or null where there is none and ps is asked instead.
     */
    protected function procDirectory(): ?string
    {
        return PHP_OS_FAMILY === 'Linux' ? '/proc' : null;
    }

    protected function sendSignal(
        int $pid,
        int $signal,
    ): void {
        posix_kill($pid, $signal);
    }

    private function signal(
        int $pid,
        int $signal,
    ): void {
        // Pid 0 and -1 would signal whole groups, pid 1 is init, and our own pid is never a target.
        if (
            $pid <= 1
            || $pid === getmypid()
        ) {
            return;
        }

        $this->sendSignal($pid, $signal);
    }

    /**
     * @return list<ScannedProcess>
     * @throws ProcessException
     */
    private function readProc(
        string $directory,
    ): array {
        try {
            $entries = scandir($directory, context: StreamContext::throwing());
        } catch (StreamException $exception) {
            throw ProcessException::processTableUnreadable(
                reason: "$directory cannot be read (" . StreamContext::reason($exception) . ')',
                previous: $exception,
            );
        }

        $processes = [];

        foreach ($entries ?: [] as $entry) {
            if (!ctype_digit($entry)) {
                continue;
            }

            // The process may have ended since the listing: then the open fails, which returns false, or the read
            // after it does, which raises a notice that no stream context stops and may leave half a line.
            $stat = ErrorCapture::run(
                $reason,
                fn (): string|false => file_get_contents("$directory/$entry/stat", context: StreamContext::silent()),
            );

            if (
                $stat === false
                || $reason !== null
            ) {
                continue;
            }

            $process = $this->parseStat((int) $entry, $stat);

            if ($process !== null) {
                $processes[] = $process;
            }
        }

        return $processes;
    }

    private function parseStat(
        int $pid,
        string $stat,
    ): ?ScannedProcess {
        // The command name is in parentheses and may contain spaces and ')': the fields start after the last one.
        $close = strrpos($stat, ')');

        if ($close === false) {
            return null;
        }

        $fields = explode(' ', substr($stat, $close + 2));

        // State, parent pid, ..., start time as the 20th field.
        if (
            count($fields) < 20
            || !ctype_digit($fields[1])
        ) {
            return null;
        }

        return new ScannedProcess($pid, (int) $fields[1], $fields[0], $fields[19]);
    }

    /**
     * @return list<ScannedProcess>
     * @throws ProcessException
     */
    private function readPs(): array
    {
        $process = ErrorCapture::run(
            $reason,
            function () use (&$pipes) {
                return proc_open(
                    ['ps', '-axo', 'pid=,ppid=,stat=,lstart='],
                    [0 => ['null'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes,
                );
            },
        );

        if ($process === false) {
            throw ProcessException::processTableUnreadable("ps could not be started ($reason)");
        }

        $output = (string) stream_get_contents($pipes[1]);
        $errors = trim((string) stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        if ($exitCode !== 0) {
            throw ProcessException::processTableUnreadable("ps ended with exit code $exitCode: $errors");
        }

        $processes = [];

        foreach (explode("\n", $output) as $line) {
            // The start time is the rest of the line.
            if (preg_match('/^\s*(\d+)\s+(\d+)\s+(\S+)\s+(\S.*?)\s*$/', $line, $match) === 1) {
                $processes[] = new ScannedProcess((int) $match[1], (int) $match[2], $match[3], $match[4]);
            }
        }

        return $processes;
    }
}
