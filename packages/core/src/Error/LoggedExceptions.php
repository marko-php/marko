<?php

declare(strict_types=1);

namespace Marko\Core\Error;

use Marko\Core\Contracts\ResettableInterface;
use Override;
use Throwable;
use WeakMap;

/**
 * The exceptions of one request that are already written to a log.
 *
 * A writer of exceptions (the log reporter, the router's PHP error log line)
 * adds what it wrote; a second writer (the RoadRunner worker) checks first, so
 * one exception makes one record. It means "written to a log", not "reported":
 * a report to an external service must not hide an exception from the worker.
 */
class LoggedExceptions implements ResettableInterface
{
    /** @var WeakMap<Throwable, true> */
    private WeakMap $exceptions;

    public function __construct()
    {
        $this->exceptions = new WeakMap();
    }

    public function add(
        Throwable $throwable,
    ): void {
        $this->exceptions[$throwable] = true;
    }

    public function has(
        Throwable $throwable,
    ): bool {
        return isset($this->exceptions[$throwable]);
    }

    #[Override]
    public function reset(): void
    {
        $this->exceptions = new WeakMap();
    }
}
