<?php

declare(strict_types=1);

namespace Marko\Log;

use Marko\Core\Support\ErrorCapture;
use Marko\Core\Support\StreamContext;
use Marko\Log\Exceptions\LogWriteException;
use Psr\Clock\ClockInterface;
use StreamException;

/**
 * The one rule that decides whether a log file is expired, and how it is deleted. Shared by log:clear and the file handler.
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

    /**
     * @return bool True when the file was deleted, false when it was already gone
     * @throws LogWriteException When the file is still there after the deletion failed
     */
    public function delete(
        string $file,
    ): bool {
        $previous = null;

        try {
            $deleted = unlink($file, StreamContext::throwing());
            $reason = $deleted ? null : (StreamContext::lastReason() ?? 'unlink() failed');
        } catch (StreamException $e) {
            $previous = $e;
            $reason = StreamContext::reason($e);
        }

        if ($reason === null) {
            return true;
        }

        // Several processes may delete the same expired file, so a file that is gone is not a failure.
        clearstatcache(true, $file);

        if (
            !file_exists($file)
            && !is_link($file)
        ) {
            return false;
        }

        throw LogWriteException::notDeleted(path: $file, reason: $reason, previous: $previous);
    }
}
