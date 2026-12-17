<?php

declare(strict_types=1);

namespace Marko\Process\Tests;

use Marko\Process\ProcessTree;
use Marko\Process\ScannedProcess;
use Throwable;
use Time\Duration;

/**
 * A ProcessTree that reads its process table from a script and records its signals instead of sending them, so
 * a test can use any pid without touching a real process.
 */
class ScriptedProcessTree extends ProcessTree
{
    /** @var list<array{int, int}> Every signal as [pid, signal] */
    public array $signals = [];

    private int $position = 0;

    /**
     * @param list<array<int, ScannedProcess>|Throwable> $scans One entry per scan, the last one repeats
     */
    public function __construct(
        int $rootPid,
        private readonly array $scans,
        ?Duration $killLimit = null,
    ) {
        parent::__construct($rootPid, $killLimit);
    }

    /**
     * @return array<int, ScannedProcess> The rows of a process table, by pid
     */
    public static function table(
        ScannedProcess ...$processes,
    ): array {
        $table = [];

        foreach ($processes as $process) {
            $table[$process->pid] = $process;
        }

        return $table;
    }

    /**
     * The signals sent to one pid.
     *
     * @return list<int>
     */
    public function signalsTo(
        int $pid,
    ): array {
        return array_values(array_map(
            fn (array $signal): int => $signal[1],
            array_filter($this->signals, fn (array $signal): bool => $signal[0] === $pid),
        ));
    }

    protected function scan(): array
    {
        $scan = $this->scans[min($this->position++, count($this->scans) - 1)];

        if ($scan instanceof Throwable) {
            throw $scan;
        }

        return $scan;
    }

    protected function sendSignal(
        int $pid,
        int $signal,
    ): void {
        $this->signals[] = [$pid, $signal];
    }
}
