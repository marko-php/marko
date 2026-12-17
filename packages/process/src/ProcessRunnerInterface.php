<?php

declare(strict_types=1);

namespace Marko\Process;

use Marko\Process\Exceptions\ProcessException;
use SensitiveParameter;
use Time\Duration;

interface ProcessRunnerInterface
{
    /**
     * Run a command, wait for it to end and return what it printed.
     *
     * A command that exits with a non-zero code is a result, not an exception: call
     * ProcessResult::throwIfFailed() to turn it into one.
     *
     * @param list<string> $command The executable and its arguments, never a shell string
     * @param ?Duration $timeout How long the command may run, or null for no limit
     * @param ?string $workingDirectory Where to run it, or null for the current directory
     * @param array<string, string> $env Added to the environment of the current process
     * @param ?string $input What to write to the standard input of the command
     * @throws ProcessException When the command is invalid or cannot be started
     */
    public function run(
        array $command,
        ?Duration $timeout = null,
        ?string $workingDirectory = null,
        #[SensitiveParameter] array $env = [],
        #[SensitiveParameter] ?string $input = null,
    ): ProcessResult;
}
