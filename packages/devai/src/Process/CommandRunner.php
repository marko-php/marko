<?php

declare(strict_types=1);

namespace Marko\DevAi\Process;

use Marko\Process\Exceptions\ProcessException;
use Marko\Process\ProcessRunnerInterface;
use Marko\Process\ProcOpenProcessRunner;

class CommandRunner implements CommandRunnerInterface
{
    public function __construct(
        private readonly ProcessRunnerInterface $processRunner = new ProcOpenProcessRunner(),
    ) {}

    /**
     * @param list<string> $args
     * @return array{exitCode: int, stdout: string, stderr: string}
     */
    public function run(
        string $command,
        array $args = [],
    ): array {
        try {
            $result = $this->processRunner->run([$command, ...array_values($args)]);
        } catch (ProcessException $exception) {
            return [
                'exitCode' => 127,
                'stdout' => '',
                'stderr' => "Could not start `$command`: " . $exception->getMessage(),
            ];
        }

        return ['exitCode' => $result->exitCode, 'stdout' => $result->stdout, 'stderr' => $result->stderr];
    }

    public function isOnPath(
        string $binary,
    ): bool {
        // `command` is a shell builtin, so it has to run inside sh. The binary name is
        // passed as a positional parameter ($1), never interpolated into the script.
        $result = $this->run('sh', ['-c', 'command -v "$1"', 'sh', $binary]);

        return $result['exitCode'] === 0
            && trim($result['stdout']) !== '';
    }
}
