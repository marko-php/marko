<?php

declare(strict_types=1);

namespace Marko\Process;

use Marko\Process\Exceptions\ProcessFailedException;

/**
 * What a finished command left behind: its exit code and its output.
 *
 * A command ended by signal N has exit code 128 + N, as a shell reports it.
 */
readonly class ProcessResult
{
    /**
     * @param list<string> $command The command that was run, empty for a result made by hand
     */
    public function __construct(
        public int $exitCode = 0,
        public string $stdout = '',
        public string $stderr = '',
        public bool $timedOut = false,
        public array $command = [],
    ) {}

    public function successful(): bool
    {
        return $this->exitCode === 0
            && !$this->timedOut;
    }

    /**
     * @throws ProcessFailedException
     */
    public function throwIfFailed(): self
    {
        if ($this->successful()) {
            return $this;
        }

        throw new ProcessFailedException($this);
    }
}
