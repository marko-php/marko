<?php

declare(strict_types=1);

namespace Marko\ErrorsSimple\Tests\Fixtures;

use Marko\Errors\Contracts\DeprecationLogInterface;
use Marko\Errors\ErrorReport;

/**
 * Keeps every recorded report in memory.
 */
class RecordingDeprecationLog implements DeprecationLogInterface
{
    /** @var ErrorReport[] */
    public array $recorded = [];

    public function record(
        ErrorReport $report,
    ): void {
        $this->recorded[] = $report;
    }
}
