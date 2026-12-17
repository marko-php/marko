<?php

declare(strict_types=1);

namespace Marko\Filesystem\Local\Tests\Support;

/**
 * A stream wrapper that stands in for a state directory on a full or failing disk: the calls
 * named in $failing answer false (or write nothing) without raising a warning, as a disk does
 * when it runs out of space half way. Everything else succeeds and keeps nothing. Failures:
 * mkdir, write, rename, vanishing (see url_stat()).
 */
class FailingStateStream
{
    private const string PROTOCOL = 'marko-failing-state';

    /** @var list<string> */
    public static array $failing = [];

    /** @var resource|null Set by PHP when the stream is opened with a context */
    public mixed $context = null;

    /** @var list<string> */
    private array $entries = [];

    /**
     * Registers the wrapper, makes the given calls fail and returns the state directory to use.
     *
     * @param list<string> $failing
     */
    public static function directory(
        array $failing,
    ): string {
        if (!in_array(self::PROTOCOL, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::PROTOCOL, self::class);
        }

        self::$failing = $failing;

        return self::PROTOCOL . '://state';
    }

    public function mkdir(
        string $path,
        int $mode,
        int $options,
    ): bool {
        return !in_array('mkdir', self::$failing, true);
    }

    public function rename(
        string $from,
        string $to,
    ): bool {
        return !in_array('rename', self::$failing, true);
    }

    public function stream_open(
        string $path,
        string $mode,
        int $options,
        ?string &$openedPath,
    ): bool {
        return true;
    }

    public function stream_write(
        string $data,
    ): int {
        return in_array('write', self::$failing, true) ? 0 : strlen($data);
    }

    public function stream_flush(): bool
    {
        return true;
    }

    public function stream_close(): void {}

    public function stream_lock(
        int $operation,
    ): bool {
        return true;
    }

    public function stream_metadata(
        string $path,
        int $option,
        mixed $value,
    ): bool {
        return true;
    }

    /**
     * With 'vanishing' every directory exists for a quiet lookup (is_dir()) and cannot be
     * read for any other (filemtime()), as one that another request removes in between.
     *
     * @return array<string, int>|false
     */
    public function url_stat(
        string $path,
        int $flags,
    ): array|false {
        if (
            in_array('vanishing', self::$failing, true)
            && ($flags & STREAM_URL_STAT_QUIET) !== 0
        ) {
            return ['mode' => 040755, 'mtime' => 0];
        }

        return false;
    }

    public function dir_opendir(
        string $path,
        int $options,
    ): bool {
        $this->entries = in_array('vanishing', self::$failing, true) ? [str_repeat('b', 32)] : [];

        return true;
    }

    public function dir_readdir(): string|false
    {
        return array_shift($this->entries) ?? false;
    }

    public function dir_closedir(): bool
    {
        return true;
    }

    public function dir_rewinddir(): bool
    {
        return true;
    }
}
