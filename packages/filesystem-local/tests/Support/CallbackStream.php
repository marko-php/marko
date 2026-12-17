<?php

declare(strict_types=1);

namespace Marko\Filesystem\Local\Tests\Support;

use Closure;

/**
 * A readable stream whose first read runs a callback, so a test can start a
 * second call while the first one is still reading its source.
 */
class CallbackStream
{
    private const string PROTOCOL = 'marko-callback';

    /** @var resource|null Set by PHP when the stream is opened with a context */
    public mixed $context = null;

    private string $contents = '';

    private int $position = 0;

    private ?Closure $onRead = null;

    /**
     * @return resource
     */
    public static function open(
        string $contents,
        Closure $onRead,
    ): mixed {
        if (!in_array(self::PROTOCOL, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::PROTOCOL, self::class);
        }

        $context = stream_context_create([
            self::PROTOCOL => ['contents' => $contents, 'onRead' => $onRead],
        ]);

        return fopen(self::PROTOCOL . '://source', 'rb', context: $context);
    }

    public function stream_open(
        string $path,
        string $mode,
        int $options,
        ?string &$openedPath,
    ): bool {
        $settings = stream_context_get_options($this->context)[self::PROTOCOL];
        $this->contents = $settings['contents'];
        $this->onRead = $settings['onRead'];

        return true;
    }

    public function stream_read(
        int $count,
    ): string {
        if ($this->onRead !== null) {
            $onRead = $this->onRead;
            $this->onRead = null;
            $onRead();
        }

        $chunk = substr($this->contents, $this->position, $count);
        $this->position += strlen($chunk);

        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->position >= strlen($this->contents);
    }

    /**
     * @return array<string, int>
     */
    public function stream_stat(): array
    {
        return [];
    }
}
