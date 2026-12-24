<?php

declare(strict_types=1);

namespace Marko\Errors\Contracts;

use Marko\Errors\ErrorReport;

/**
 * Contract for recording a deprecation, so it is noticed before the release that removes it.
 *
 * record() runs inside PHP's error handler, so it must not throw. An implementation must not
 * depend on ErrorHandlerInterface (the handlers depend on the log, so that is a circular
 * dependency), or on anything a module's boot callback sets up: the log is built in the boot
 * callback of marko/errors-simple, before most modules boot.
 */
interface DeprecationLogInterface
{
    /**
     * Record a deprecation. Must not throw.
     */
    public function record(ErrorReport $report): void;
}
