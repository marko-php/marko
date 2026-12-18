<?php

declare(strict_types=1);

namespace Marko\DevServer\Process;

/**
 * Finds the exit code of a command started with proc_open().
 *
 * proc_get_status() reaps a command that has already ended and reports its exit
 * code once, so that call decides: a command that is no longer running has its
 * code taken from it, and pcntl_waitpid() waits only for one that still runs.
 * When the status was collected elsewhere the code is unknown: wait() returns null,
 * and record() writes no status file and returns 1, so an unknown code never reads
 * as success.
 *
 * The detached supervisor loads this file with require and no autoloader, so
 * the class may only use PHP functions.
 */
class CommandExit
{
    /**
     * @param resource $process The proc_open() resource of the command
     */
    public function wait(
        mixed $process,
    ): ?int {
        $info = proc_get_status($process);

        if (!$info['running']) {
            if ($info['signaled']) {
                return 128 + $info['termsig'];
            }

            return $info['exitcode'] === -1 ? null : $info['exitcode'];
        }

        if (pcntl_waitpid($info['pid'], $waitStatus) !== $info['pid']) {
            return null;
        }

        return pcntl_wifexited($waitStatus) ? pcntl_wexitstatus($waitStatus) : 128 + (int) pcntl_wtermsig($waitStatus);
    }

    /**
     * Wait for the command, write its exit code to the status file and return it.
     *
     * @param resource $process The proc_open() resource of the command
     */
    public function record(
        mixed $process,
        string $statusFile,
    ): int {
        $code = $this->wait($process);

        if ($code === null) {
            return 1;
        }

        // Silent on purpose: the status directory is gone once the probe window is over
        @file_put_contents($statusFile, (string) $code);

        return $code;
    }
}
