<?php

declare(strict_types=1);

namespace Marko\Process\Exceptions;

use Marko\Process\ProcessResult;

/**
 * A command that ran and failed.
 */
class ProcessFailedException extends ProcessException
{
    private const int OUTPUT_LIMIT_BYTES = 2000;

    public function __construct(
        public readonly ProcessResult $result,
    ) {
        $subject = $result->command === []
            ? 'The command'
            : 'Command "' . implode(' ', array_map(self::display(...), $result->command)) . '"';

        $outcome = $result->timedOut
            ? ' timed out.'
            : ' failed with exit code ' . $result->exitCode . '.';

        $output = self::endOf(rtrim($result->stderr !== '' ? $result->stderr : $result->stdout));

        parent::__construct(
            message: $subject . $outcome . ($output === '' ? '' : "\n" . $output),
            context: $result->timedOut
                ? 'The command did not finish within its timeout and was ended with everything it started.'
                : 'The command ended with a non-zero exit code.',
            suggestion: $result->timedOut
                ? 'Raise the timeout, or find out why the command takes so long. The output so far is in $exception->result.'
                : 'Read the output above, or inspect the result with $exception->result.',
        );
    }

    /**
     * An argument as a reader expects to see it. For display only: it is never executed.
     */
    private static function display(
        string $argument,
    ): string {
        if (preg_match('/^[A-Za-z0-9_@%+=:,.\/-]+$/', $argument) === 1) {
            return $argument;
        }

        return "'" . str_replace("'", "'\\''", $argument) . "'";
    }

    /**
     * The last bytes of an output, marked when cut and never cut inside a UTF-8 character.
     */
    private static function endOf(
        string $output,
    ): string {
        if (strlen($output) <= self::OUTPUT_LIMIT_BYTES) {
            return $output;
        }

        $end = substr($output, -self::OUTPUT_LIMIT_BYTES);

        // Skip the continuation bytes (10xxxxxx) of a character whose start was cut off.
        while (
            $end !== ''
            && (ord($end[0]) & 0xC0) === 0x80
        ) {
            $end = substr($end, 1);
        }

        return '[output truncated, only the end is shown]' . "\n" . $end;
    }
}
