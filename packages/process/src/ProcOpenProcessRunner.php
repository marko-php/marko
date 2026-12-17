<?php

declare(strict_types=1);

namespace Marko\Process;

use Marko\Core\Support\ErrorCapture;
use Marko\Process\Exceptions\ProcessException;
use SensitiveParameter;
use Throwable;
use Time\Duration;

readonly class ProcOpenProcessRunner implements ProcessRunnerInterface
{
    private const int WAIT_MICROSECONDS = 50_000;

    // The SIG* constants come from ext-pcntl, which FPM images do not have.
    private const int SIGKILL = 9;

    private const int TREE_SCAN_MICROSECONDS = 100_000;

    private Duration $gracePeriod;

    /**
     * @param ?Duration $gracePeriod How long a command may clean up after SIGTERM before it is killed, 2 seconds by default
     */
    public function __construct(
        ?Duration $gracePeriod = null,
    ) {
        $this->gracePeriod = $gracePeriod ?? Duration::fromSeconds(2);
    }

    /**
     * @throws ProcessException
     */
    public function run(
        array $command,
        ?Duration $timeout = null,
        ?string $workingDirectory = null,
        #[SensitiveParameter] array $env = [],
        #[SensitiveParameter] ?string $input = null,
    ): ProcessResult {
        ProcessArguments::validate($command, $timeout);

        if (
            $timeout !== null
            && !$this->hasPosix()
        ) {
            throw ProcessException::timeoutNeedsPosix();
        }

        [$process, $pipes] = $this->start($command, $workingDirectory, $env, $input);

        $deadline = $timeout === null ? null : Deadline::after($timeout);
        $timedOut = false;
        $tree = null;

        try {
            $status = $this->waitForExit($process, $pipes, $deadline);

            if ($status['running']) {
                $timedOut = true;
                $tree = new ProcessTree($status['pid']);
                $status = $this->endTree($process, $pipes, $tree);
            }

            $pipes->drain();
        } catch (Throwable $exception) {
            $this->endAfterFailure($process, $tree);

            throw $exception;
        } finally {
            $pipes->close();

            // proc_close() waits for the process without a limit, so only call it for one that has exited.
            if (!proc_get_status($process)['running']) {
                proc_close($process);
            }
        }

        return new ProcessResult(
            exitCode: $status['signaled'] ? 128 + $status['termsig'] : $status['exitcode'],
            stdout: $pipes->stdout,
            stderr: $pipes->stderr,
            timedOut: $timedOut,
            command: $command,
        );
    }

    /**
     * Something threw while the command was running (a signal handler, for one), and the caller is waiting for
     * that exception: end the command and everything it started, at once and without a grace period.
     *
     * @param resource $process
     */
    private function endAfterFailure(
        mixed $process,
        ?ProcessTree $tree,
    ): void {
        $status = proc_get_status($process);

        if (!$this->hasPosix()) {
            if ($status['running']) {
                proc_terminate($process, self::SIGKILL);
            }

            return;
        }

        // A process that proc_get_status() has reaped may have a new owner of its pid: never signal it again.
        // Its descendants are still known to a tree that was made before.
        $tree ??= $status['running'] ? new ProcessTree($status['pid']) : null;

        try {
            $tree?->kill();
        } catch (ProcessException) {
            // The caller gets its own exception, not this one.
        }
    }

    protected function hasPosix(): bool
    {
        return function_exists('posix_kill');
    }

    /**
     * End a command that outlived its timeout together with everything it started.
     *
     * @param resource $process
     * @return array<string, mixed> The status that shows the exit
     * @throws ProcessException
     */
    private function endTree(
        mixed $process,
        ProcessPipes $pipes,
        ProcessTree $tree,
    ): array {
        $tree->terminate();

        $graceEnds = Deadline::after($this->gracePeriod);
        $scanDue = Deadline::after(Duration::fromMicroseconds(self::TREE_SCAN_MICROSECONDS));
        $status = proc_get_status($process);

        // Keep reading while the command cleans up. ps is a new process each time, so scan every 100 ms, not every turn.
        while (!$graceEnds->hasPassed()) {
            if ($scanDue->hasPassed()) {
                if (!$tree->refresh()) {
                    break;
                }

                $scanDue = Deadline::after(Duration::fromMicroseconds(self::TREE_SCAN_MICROSECONDS));
            }

            $pipes->pump(min(self::WAIT_MICROSECONDS, $graceEnds->remainingMicroseconds()));
            $status = $status['running'] ? proc_get_status($process) : $status;
        }

        $tree->kill();

        // The first status that shows the exit holds the exit code, so it is kept.
        return $status['running'] ? $this->waitForExit($process, $pipes, null) : $status;
    }

    /**
     * @param resource $process
     * @return array<string, mixed> The status that shows the exit, or a running one when the deadline passed first
     * @throws ProcessException
     */
    private function waitForExit(
        mixed $process,
        ProcessPipes $pipes,
        ?Deadline $deadline,
    ): array {
        // proc_get_status() reports the exit code only once, in the call that sees the exit.
        $status = proc_get_status($process);

        while (
            $status['running']
            && !$deadline?->hasPassed()
        ) {
            // The wait never goes past the deadline.
            $pipes->pump(min(self::WAIT_MICROSECONDS, $deadline?->remainingMicroseconds() ?? self::WAIT_MICROSECONDS));
            $status = proc_get_status($process);
        }

        return $status;
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $env
     * @return array{resource, ProcessPipes}
     * @throws ProcessException
     */
    private function start(
        array $command,
        ?string $workingDirectory,
        #[SensitiveParameter] array $env,
        #[SensitiveParameter] ?string $input,
    ): array {
        if (
            $workingDirectory !== null
            && !is_dir($workingDirectory)
        ) {
            throw ProcessException::workingDirectoryMissing($workingDirectory);
        }

        $descriptors = [0 => $input === null ? ['null'] : ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $environment = $this->environment($env);

        $process = ErrorCapture::run(
            $reason,
            function () use ($command, $descriptors, &$pipes, $workingDirectory, $environment) {
                return proc_open($command, $descriptors, $pipes, $workingDirectory, $environment);
            },
        );

        if ($process === false) {
            throw $this->startFailure($command[0], (string) $reason);
        }

        return [$process, new ProcessPipes($pipes, $input)];
    }

    private function startFailure(
        string $executable,
        string $reason,
    ): ProcessException {
        if (!str_contains($reason, 'No such file or directory')) {
            return ProcessException::startFailed($executable, $reason);
        }

        // A name with a slash that is an existing file: what is missing is the interpreter in its `#!` line.
        return (str_contains($executable, '/') && is_file($executable))
            ? ProcessException::interpreterMissing($executable)
            : ProcessException::executableMissing($executable);
    }

    /**
     * @param array<string, string> $added
     * @return ?list<string> The environment as NAME=value strings, or null for the one the process already has
     */
    private function environment(
        #[SensitiveParameter] array $added,
    ): ?array {
        if ($added === []) {
            return null;
        }

        // Plain getenv() also returns the request variables under FPM, so a client's `Proxy:` header would reach
        // the command as HTTP_PROXY. Asking for each name with local_only returns the real environment only.
        $variables = [];

        foreach (array_keys(getenv()) as $name) {
            $value = getenv((string) $name, true);

            if ($value !== false) {
                $variables[(string) $name] = $value;
            }
        }

        $variables = [...$variables, ...$added];

        // A list of NAME=value strings: with names as array keys PHP leaves out every variable with an empty value.
        return array_map(
            fn (string $name, string $value): string => $name . '=' . $value,
            array_keys($variables),
            $variables,
        );
    }
}
