<?php

declare(strict_types=1);

namespace Marko\Queue\Database\Tests\Fixtures;

use Marko\Queue\FailableJobInterface;
use Marko\Queue\Job;
use Throwable;

/**
 * Job whose failed() reports to the FailedHookRecorder the container passes in.
 */
class FailableCrashJob extends Job implements FailableJobInterface
{
    public function __construct(
        public string $message = 'crashy',
    ) {}

    public function handle(): void {}

    public function failed(
        Throwable $exception,
        FailedHookRecorder $recorder,
    ): void {
        $recorder->record($this->message, $exception);
    }
}
