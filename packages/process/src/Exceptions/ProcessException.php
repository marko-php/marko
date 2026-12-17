<?php

declare(strict_types=1);

namespace Marko\Process\Exceptions;

use Marko\Core\Exceptions\MarkoException;
use Throwable;

/**
 * A command that could not be run.
 */
class ProcessException extends MarkoException
{
    public static function invalidCommand(
        string $reason,
    ): self {
        return new self(
            message: 'Invalid command: ' . $reason,
            context: 'A command is the executable followed by its arguments, as a list of strings. It is never a shell string.',
            suggestion: "Pass a list such as ['git', 'status'], with a non-empty executable and no NUL bytes in any argument.",
        );
    }

    public static function invalidTimeout(): self
    {
        return new self(
            message: 'Invalid timeout: it must be longer than zero.',
            context: 'A timeout of zero or less would end the command before it could run.',
            suggestion: 'Pass a Duration such as Duration::fromSeconds(30), or null for no time limit.',
        );
    }

    public static function workingDirectoryMissing(
        string $workingDirectory,
    ): self {
        return new self(
            message: "Cannot start the command: the working directory '$workingDirectory' does not exist.",
            context: 'The command was to run in this directory, but it is not a directory on this machine.',
            suggestion: 'Create the directory first, or pass a working directory that exists, or null to use the current one.',
        );
    }

    public static function executableMissing(
        string $executable,
    ): self {
        $where = str_contains($executable, '/')
            ? "'$executable' does not exist."
            : "'$executable' was not found in the PATH of the current process (a PATH in the env argument does not change that).";

        return new self(
            message: "Cannot start the command: $where",
            context: 'The command is run directly, without a shell, so the executable must be a file that exists.',
            suggestion: 'Install the program, or pass its full path as the first element of the command.',
        );
    }

    public static function interpreterMissing(
        string $executable,
    ): self {
        return new self(
            message: "Cannot start the command: the interpreter named in the first line of '$executable' does not exist.",
            context: "The file '$executable' exists, but it is a script whose '#!' line points to a program that is missing.",
            suggestion: "Install that interpreter, or fix the '#!' line of the script.",
        );
    }

    public static function startFailed(
        string $executable,
        string $reason,
    ): self {
        return new self(
            message: "Cannot start the command: '$executable' cannot be run ($reason).",
            context: 'The operating system refused to start the process.',
            suggestion: "Check that '$executable' is an executable file that the current user may run.",
        );
    }

    public static function timeoutNeedsPosix(): self
    {
        return new self(
            message: 'Cannot run the command with a timeout: the posix extension is not loaded.',
            context: 'A timeout ends the command together with every process it started, and the signals for that come from ext-posix. Nothing was started.',
            suggestion: 'Install or enable ext-posix, or run the command without a timeout.',
        );
    }

    /**
     * @param list<int> $pids
     */
    public static function processesLeft(
        array $pids,
    ): self {
        $list = implode(', ', $pids);

        return new self(
            message: "Cannot end the command: process(es) $list are still running after SIGKILL.",
            context: 'A process that belongs to another user (after sudo) or is stuck in the kernel cannot be ended by this process.',
            suggestion: "End the process(es) by hand, for example with 'kill -9 $list' as the user who owns them.",
        );
    }

    public static function processTableUnreadable(
        string $reason,
        ?Throwable $previous = null,
    ): self {
        return new self(
            message: "Cannot find the processes the command started: $reason",
            context: 'Ending a command with everything it started needs the list of running processes, which is read from /proc on Linux and from the ps command elsewhere.',
            suggestion: 'Make /proc readable (check open_basedir), or install ps. The command itself was ended.',
            previous: $previous,
        );
    }

    public static function waitFailed(
        string $reason,
    ): self {
        return new self(
            message: "Cannot wait for the command: $reason",
            context: 'Waiting for the output of the command failed for a reason other than a signal, so going on would loop forever.',
            suggestion: 'The command was ended. If the process has very many files open, raise the limit of open files and try again.',
        );
    }
}
