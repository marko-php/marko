<?php

declare(strict_types=1);

namespace Marko\Testing\Fake;

use Marko\Process\Exceptions\ProcessException;
use Marko\Process\ProcessArguments;
use Marko\Process\ProcessResult;
use Marko\Process\ProcessRunnerInterface;
use Marko\Testing\Exceptions\AssertionFailedException;
use Marko\Testing\Fake\Process\RecordedProcess;
use Marko\Testing\Http\AssertionCounter;
use SensitiveParameter;
use Time\Duration;

/**
 * In-memory ProcessRunnerInterface for tests.
 *
 * A stub matches every command that starts with the given words. The first registered stub that matches wins.
 */
class FakeProcessRunner implements ProcessRunnerInterface
{
    /** @var array<RecordedProcess> */
    public private(set) array $processes = [];

    /** @var array<array{command: list<string>, result: ProcessResult|ProcessException}> */
    private array $stubs = [];

    /**
     * Answer every command that starts with $command. An empty list matches every command.
     *
     * @param list<string> $command
     */
    public function stub(
        array $command,
        ProcessResult|ProcessException $result,
    ): self {
        $this->stubs[] = ['command' => $command, 'result' => $result];

        return $this;
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $env
     *
     * @throws AssertionFailedException|ProcessException
     */
    public function run(
        array $command,
        ?Duration $timeout = null,
        ?string $workingDirectory = null,
        #[SensitiveParameter] array $env = [],
        #[SensitiveParameter] ?string $input = null,
    ): ProcessResult {
        ProcessArguments::validate($command, $timeout);

        $stub = array_find($this->stubs, fn (array $stub): bool => $this->startsWith($command, $stub['command']));

        if ($stub === null) {
            throw AssertionFailedException::strayProcess($command);
        }

        $this->processes[] = new RecordedProcess($command, $timeout, $workingDirectory, $env, $input);

        $result = $stub['result'];

        if ($result instanceof ProcessException) {
            throw $result;
        }

        return new ProcessResult(
            exitCode: $result->exitCode,
            stdout: $result->stdout,
            stderr: $result->stderr,
            timedOut: $result->timedOut,
            command: $command,
        );
    }

    /**
     * Whether a command that starts with $command has run. An empty list matches every command.
     *
     * @param list<string> $command
     */
    public function hasRun(
        array $command,
    ): bool {
        return array_any(
            $this->processes,
            fn (RecordedProcess $process): bool => $this->startsWith($process->command, $command),
        );
    }

    /**
     * @param list<string> $command
     *
     * @throws AssertionFailedException
     */
    public function assertRan(
        array $command,
    ): void {
        if (!$this->hasRun($command)) {
            throw AssertionFailedException::expectedProcess(
                $command,
                array_map(fn (RecordedProcess $process): array => $process->command, $this->processes),
            );
        }

        AssertionCounter::passed();
    }

    /**
     * @param list<string> $command
     *
     * @throws AssertionFailedException
     */
    public function assertNotRan(
        array $command,
    ): void {
        if ($this->hasRun($command)) {
            throw AssertionFailedException::unexpectedProcess($command);
        }

        AssertionCounter::passed();
    }

    /**
     * @throws AssertionFailedException
     */
    public function assertRanCount(
        int $expected,
    ): void {
        $actual = count($this->processes);

        if ($actual !== $expected) {
            throw AssertionFailedException::expectedCount('processes', $expected, $actual);
        }

        AssertionCounter::passed();
    }

    /**
     * @throws AssertionFailedException
     */
    public function assertNothingRan(): void
    {
        if ($this->processes !== []) {
            throw AssertionFailedException::expectedEmpty('processes');
        }

        AssertionCounter::passed();
    }

    public function clear(): void
    {
        $this->processes = [];
        $this->stubs = [];
    }

    /**
     * @param list<string> $command
     * @param list<string> $prefix
     */
    private function startsWith(
        array $command,
        array $prefix,
    ): bool {
        return array_slice($command, 0, count($prefix)) === $prefix;
    }
}
