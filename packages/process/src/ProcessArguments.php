<?php

declare(strict_types=1);

namespace Marko\Process;

use Marko\Process\Exceptions\ProcessException;
use Time\Duration;

/**
 * The checks every ProcessRunnerInterface implementation makes before it runs a command.
 *
 * The real runner and the fake both call validate(), so a malformed command fails the same way in a test
 * as in production.
 */
class ProcessArguments
{
    /**
     * @param array<array-key, mixed> $command
     * @throws ProcessException
     */
    public static function validate(
        array $command,
        ?Duration $timeout,
    ): void {
        if ($command === []) {
            throw ProcessException::invalidCommand('The command is an empty list.');
        }

        if (!array_is_list($command)) {
            throw ProcessException::invalidCommand('The command is an array with keys, not a list.');
        }

        foreach ($command as $position => $argument) {
            if (!is_string($argument)) {
                throw ProcessException::invalidCommand(
                    'Argument ' . $position . ' is of type ' . get_debug_type($argument) . ', not a string.',
                );
            }

            if (str_contains($argument, "\0")) {
                throw ProcessException::invalidCommand('Argument ' . $position . ' contains a NUL byte.');
            }
        }

        if ($command[0] === '') {
            throw ProcessException::invalidCommand('The executable name is empty.');
        }

        if (
            $timeout !== null
            && Duration::compare($timeout, Duration::fromSeconds(0)) <= 0
        ) {
            throw ProcessException::invalidTimeout();
        }
    }
}
