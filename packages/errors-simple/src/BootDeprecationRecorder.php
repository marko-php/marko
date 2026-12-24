<?php

declare(strict_types=1);

namespace Marko\ErrorsSimple;

use ErrorException;
use Marko\Errors\Contracts\DeprecationLogInterface;
use Marko\Errors\ErrorReport;
use Marko\Errors\Severity;
use Psr\Clock\ClockInterface;

/**
 * Records the deprecations core collected during boot, before an error handler was registered.
 *
 * PHP already reported them as they were raised, so nothing is printed here.
 */
readonly class BootDeprecationRecorder
{
    public function __construct(
        private DeprecationLogInterface $deprecationLog,
        private ClockInterface $clock,
    ) {}

    /**
     * @param array<int, array{level: int, message: string, file: string, line: int}> $deprecations
     */
    public function record(
        array $deprecations,
    ): void {
        foreach ($deprecations as ['level' => $level, 'message' => $message, 'file' => $file, 'line' => $line]) {
            $this->deprecationLog->record(ErrorReport::fromThrowable(
                new ErrorException($message, 0, $level, $file, $line),
                Severity::Deprecated,
                $this->clock->now(),
            ));
        }
    }
}
