<?php

declare(strict_types=1);

namespace Marko\Testing\Console;

use Marko\Testing\Exceptions\AssertionFailedException;
use Marko\Testing\Http\AssertionCounter;

/**
 * What a console command left behind: its exit code and what it wrote to standard
 * output and standard error.
 */
readonly class CommandResult
{
    public function __construct(
        public string $command,
        public int $exitCode,
        public string $stdout,
        public string $stderr,
    ) {}

    /**
     * @throws AssertionFailedException
     */
    public function assertSuccessful(): self
    {
        if ($this->exitCode !== 0) {
            $this->fail("Expected the command to succeed with exit code 0 but it exited with $this->exitCode.");
        }

        return $this->passed();
    }

    /**
     * @throws AssertionFailedException
     */
    public function assertFailed(): self
    {
        if ($this->exitCode === 0) {
            $this->fail('Expected the command to fail with a non-zero exit code but it exited with 0.');
        }

        return $this->passed();
    }

    /**
     * @throws AssertionFailedException
     */
    public function assertOutputContains(
        string $text,
    ): self {
        if (!str_contains($this->stdout, $text)) {
            $this->fail("Expected the standard output to contain '$text' but it does not.");
        }

        return $this->passed();
    }

    /**
     * @throws AssertionFailedException
     */
    private function fail(
        string $expectation,
    ): never {
        throw AssertionFailedException::commandAssertion(
            expectation: $expectation,
            command: $this->command,
            exitCode: $this->exitCode,
            stdout: $this->stdout,
            stderr: $this->stderr,
        );
    }

    private function passed(): self
    {
        AssertionCounter::passed();

        return $this;
    }
}
