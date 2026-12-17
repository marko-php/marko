<?php

declare(strict_types=1);

namespace Marko\Roadrunner\Tests\Worker;

use Override;
use Psr\Log\AbstractLogger;
use Stringable;

/**
 * A PSR logger that keeps every message it was given, so a test can see what
 * {@see WorkerLogger} wrote.
 */
class RecordingPsrLogger extends AbstractLogger
{
    /** @var array<int, string> */
    public private(set) array $messages = [];

    /**
     * @param array<string, mixed> $context
     */
    #[Override]
    public function log(
        mixed $level,
        string|Stringable $message,
        array $context = [],
    ): void {
        $this->messages[] = (string) $message;
    }
}
