<?php

declare(strict_types=1);

namespace Marko\Process\Tests;

/**
 * A stand-in for /proc with two processes. The stat file of one reads normally. The other process exits while its
 * stat file is read: the first read hands out the whole line, and the next one fails with the notice that PHP
 * raises for a real /proc file.
 */
class ExitingProcStreamWrapper
{
    public const string SCHEME = 'marko-exiting-proc';

    public const int RUNNING_PID = 500001;

    public const int EXITING_PID = 500002;

    /**
     * @var ?resource Set by PHP to the context of the call
     * @noinspection PhpUnused - Set by PHP's stream layer
     */
    public mixed $context = null;

    /** @var list<string> */
    private array $entries = [];

    private string $path = '';

    private int $reads = 0;

    /** @noinspection PhpUnused - Called by PHP's stream layer */
    public function dir_opendir(): bool
    {
        $this->entries = ['.', '..', (string) self::RUNNING_PID, (string) self::EXITING_PID];

        return true;
    }

    /** @noinspection PhpUnused - Called by PHP's stream layer */
    public function dir_readdir(): string|false
    {
        return array_shift($this->entries) ?? false;
    }

    /** @noinspection PhpUnused - Called by PHP's stream layer */
    public function dir_closedir(): bool
    {
        return true;
    }

    /** @noinspection PhpUnused - Called by PHP's stream layer */
    public function stream_open(
        string $path,
    ): bool {
        $this->path = $path;

        return true;
    }

    /** @noinspection PhpUnused - Called by PHP's stream layer */
    public function stream_read(): string|false
    {
        $this->reads++;
        $exits = str_contains($this->path, '/' . self::EXITING_PID . '/');

        if ($this->reads === 1) {
            $pid = $exits ? self::EXITING_PID : self::RUNNING_PID;

            return "$pid (sleep) S 1 " . str_repeat('0 ', 17) . '400000 0';
        }

        if ($exits) {
            trigger_error('Read of 8192 bytes failed with errno=3 No such process', E_USER_NOTICE);

            return false;
        }

        return '';
    }

    /** @noinspection PhpUnused - Called by PHP's stream layer */
    public function stream_eof(): bool
    {
        // The exiting process never reports the end of its file, so that it is read again and fails.
        return $this->reads > 1
            && !str_contains($this->path, '/' . self::EXITING_PID . '/');
    }

    /** @noinspection PhpUnused - Called by PHP's stream layer */
    public function stream_stat(): false
    {
        return false;
    }

    /** @noinspection PhpUnused - Called by PHP's stream layer */
    public function stream_close(): void {}
}
