<?php

declare(strict_types=1);

namespace Marko\Log;

use Marko\Core\Support\ErrorCapture;
use Psr\Clock\ClockInterface;

/**
 * The one rule that decides whether a log file is expired. Shared by log:clear and the file handler.
 */
readonly class LogRetention
{
    public function __construct(
        private int $days,
        private ClockInterface $clock,
    ) {}

    public function isExpired(
        string $file,
    ): bool {
        if ($this->days < 1) {
            return false;
        }

        $cutoff = $this->clock->now()->getTimestamp() - ($this->days * 24 * 60 * 60);

        clearstatcache(true, $file);

        $modifiedAt = ErrorCapture::run($reason, fn (): int|false => filemtime($file));

        return $modifiedAt !== false
            && $modifiedAt < $cutoff;
    }
}
