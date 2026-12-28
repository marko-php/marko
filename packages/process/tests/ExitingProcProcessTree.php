<?php

declare(strict_types=1);

namespace Marko\Process\Tests;

use Marko\Process\Exceptions\ProcessException;
use Marko\Process\ProcessTree;
use Marko\Process\ScannedProcess;

/**
 * A ProcessTree that reads its process table from ExitingProcStreamWrapper, on every operating system.
 */
class ExitingProcProcessTree extends ProcessTree
{
    /**
     * @return array<int, ScannedProcess>
     * @throws ProcessException
     */
    public function scanned(): array
    {
        return $this->scan();
    }

    protected function procDirectory(): string
    {
        return ExitingProcStreamWrapper::SCHEME . '://proc';
    }
}
