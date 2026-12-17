<?php

declare(strict_types=1);

use Marko\Filesystem\Contracts\RangedReadInterface;
use Marko\Filesystem\Exceptions\FilesystemException;
use Marko\Filesystem\Exceptions\PathException;
use Marko\Filesystem\Exceptions\PermissionException;
use Marko\Filesystem\Local\Filesystem\LocalFilesystem;
use Marko\Filesystem\Tests\Support\RangedReadContract;

function removeRangedReadRoot(
    string $root,
): void {
    if (!is_dir($root)) {
        return;
    }

    $entries = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($entries as $entry) {
        if (
            $entry->isDir()
            && !$entry->isLink()
        ) {
            rmdir($entry->getPathname());
        } else {
            unlink($entry->getPathname());
        }
    }

    rmdir($root);
}

$rangedReadRoots = [];

RangedReadContract::register(
    diskName: 'Local',
    makeDisk: function (string $path, string $contents) use (&$rangedReadRoots): RangedReadInterface {
        $root = sys_get_temp_dir() . '/marko-local-range-' . bin2hex(random_bytes(8));
        $rangedReadRoots[] = $root;
        $disk = new LocalFilesystem($root);
        $disk->write($path, $contents);

        return $disk;
    },
    cleanUp: function () use (&$rangedReadRoots): void {
        foreach ($rangedReadRoots as $root) {
            removeRangedReadRoot($root);
        }

        $rangedReadRoots = [];
    },
);

it('refuses a range outside the disk root', function (): void {
    $base = sys_get_temp_dir() . '/marko-local-range-' . bin2hex(random_bytes(8));
    $root = $base . '/root';
    $outside = $base . '/outside';
    mkdir($root, 0755, true);
    mkdir($outside, 0755, true);
    file_put_contents($outside . '/secret.txt', 'secret');
    symlink($outside . '/secret.txt', $root . '/link.txt');
    symlink($outside, $root . '/linked-dir');
    $disk = new LocalFilesystem($root);

    try {
        expect(fn () => $disk->readRange('../outside/secret.txt', 0, 3))
            ->toThrow(PathException::class)
            ->and(fn () => $disk->readRange('link.txt', 0, 3))
            ->toThrow(PathException::class)
            ->and(fn () => $disk->readRange('linked-dir/secret.txt', 0, 3))
            ->toThrow(PathException::class);
    } finally {
        unlink($root . '/link.txt');
        unlink($root . '/linked-dir');
        removeRangedReadRoot($base);
    }
});

it('writes a stream without holding it in memory', function (): void {
    $root = sys_get_temp_dir() . '/marko-local-stream-' . bin2hex(random_bytes(8));
    mkdir($root, 0755, true);
    $sourcePath = $root . '/source.bin';
    $source = fopen($sourcePath, 'w+b');
    $megabyte = str_repeat('x', 1024 * 1024);

    for ($index = 0; $index < 32; $index++) {
        fwrite($source, $megabyte);
    }

    rewind($source);
    unset($megabyte);
    $disk = new LocalFilesystem($root . '/disk');

    try {
        $before = memory_get_usage();
        memory_reset_peak_usage();

        $written = $disk->writeStream('big.bin', $source);

        $growth = memory_get_peak_usage() - $before;

        expect($written)->toBeTrue()
            ->and($growth)->toBeLessThan(8 * 1024 * 1024)
            ->and(filesize($root . '/disk/big.bin'))->toBe(32 * 1024 * 1024);
    } finally {
        fclose($source);
        removeRangedReadRoot($root);
    }
});

/**
 * A stream that delivers one chunk and then fails, as a dropped upload connection does.
 */
class FailingHalfWayStream
{
    /** @var resource|null */
    public mixed $context = null;

    private int $reads = 0;

    public function stream_open(
        string $path,
        string $mode,
        int $options,
        ?string &$openedPath,
    ): bool {
        return true;
    }

    public function stream_read(
        int $count,
    ): string|false {
        $this->reads++;

        return $this->reads === 1 ? str_repeat('x', 1000) : false;
    }

    public function stream_eof(): bool
    {
        return false;
    }

    /**
     * @return array<string, int>
     */
    public function stream_stat(): array
    {
        return [];
    }
}

it('leaves the old file in place when the source stream fails half way', function (): void {
    stream_wrapper_register('marko-failing', FailingHalfWayStream::class);
    $root = sys_get_temp_dir() . '/marko-local-stream-' . bin2hex(random_bytes(8));
    $disk = new LocalFilesystem($root);
    $disk->write('data.txt', 'old contents');
    $source = fopen('marko-failing://source', 'rb');

    try {
        expect(fn () => $disk->writeStream('data.txt', $source))
            ->toThrow(FilesystemException::class)
            ->and(file_get_contents($root . '/data.txt'))->toBe('old contents')
            ->and(scandir($root))->toBe(['.', '..', 'data.txt']);
    } finally {
        fclose($source);
        stream_wrapper_unregister('marko-failing');
        removeRangedReadRoot($root);
    }
});

it('applies the visibility option to a streamed file', function (): void {
    $root = sys_get_temp_dir() . '/marko-local-stream-' . bin2hex(random_bytes(8));
    $disk = new LocalFilesystem($root);
    $public = fopen('php://memory', 'w+b');
    fwrite($public, 'public bytes');
    rewind($public);
    $private = fopen('php://memory', 'w+b');
    fwrite($private, 'private bytes');
    rewind($private);

    try {
        $disk->writeStream('public.txt', $public, ['visibility' => 'public']);
        $disk->writeStream('private.txt', $private, ['visibility' => 'private']);

        expect($disk->visibility('public.txt'))->toBe('public')
            ->and($disk->visibility('private.txt'))->toBe('private')
            ->and($disk->read('public.txt'))->toBe('public bytes');
    } finally {
        fclose($public);
        fclose($private);
        removeRangedReadRoot($root);
    }
});

it('refuses a ranged read of a directory at the call', function (): void {
    $root = sys_get_temp_dir() . '/marko-local-range-' . bin2hex(random_bytes(8));
    mkdir($root . '/folder', 0755, true);
    $disk = new LocalFilesystem($root);

    try {
        expect(fn () => $disk->readRange('folder', 0, 3))
            ->toThrow(FilesystemException::class);
    } finally {
        removeRangedReadRoot($root);
    }
});

/**
 * A stream of 1000 bytes that reports its size but cannot seek.
 */
class NonSeekableStream
{
    public static bool $closed = false;

    /** @var resource|null */
    public mixed $context = null;

    public function stream_open(
        string $path,
        string $mode,
        int $options,
        ?string &$openedPath,
    ): bool {
        self::$closed = false;

        return true;
    }

    public function stream_read(
        int $count,
    ): string {
        return str_repeat('x', $count);
    }

    public function stream_eof(): bool
    {
        return false;
    }

    public function stream_close(): void
    {
        self::$closed = true;
    }

    /**
     * @return array<string, int>
     */
    public function stream_stat(): array
    {
        return ['size' => 1000, 'mode' => 0100644];
    }
}

readonly class NonSeekableLocalFilesystem extends LocalFilesystem
{
    public function readStream(
        string $path,
    ): mixed {
        return fopen('marko-nonseekable://source', 'rb');
    }
}

it('refuses a ranged read when the stream cannot seek', function (): void {
    stream_wrapper_register('marko-nonseekable', NonSeekableStream::class);
    $disk = new NonSeekableLocalFilesystem(sys_get_temp_dir());

    try {
        expect(fn () => $disk->readRange('data.bin', 100, 10))
            ->toThrow(FilesystemException::class, 'data.bin')
            ->and(NonSeekableStream::$closed)->toBeTrue();
    } finally {
        stream_wrapper_unregister('marko-nonseekable');
    }
});

it('throws when the source stream stops before its end without an error', function (): void {
    $root = sys_get_temp_dir() . '/marko-local-stream-' . bin2hex(random_bytes(8));
    $disk = new LocalFilesystem($root);
    $disk->write('data.txt', 'old contents');
    [$source, $sender] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    stream_set_blocking($source, false);
    fwrite($sender, 'some bytes that arrived');

    try {
        expect(fn () => $disk->writeStream('data.txt', $source))
            ->toThrow(FilesystemException::class)
            ->and(file_get_contents($root . '/data.txt'))->toBe('old contents')
            ->and(scandir($root))->toBe(['.', '..', 'data.txt']);
    } finally {
        fclose($source);
        fclose($sender);
        removeRangedReadRoot($root);
    }
});

it('names the source, not the target, when a stream stops during a copy', function (): void {
    $root = sys_get_temp_dir() . '/marko-local-stream-' . bin2hex(random_bytes(8));
    $disk = new LocalFilesystem($root);
    [$source, $sender] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    stream_set_blocking($source, false);
    fwrite($sender, 'some bytes that arrived');

    try {
        $thrown = null;

        try {
            $disk->writeStream('data.txt', $source);
        } catch (FilesystemException $e) {
            $thrown = $e;
        }

        expect($thrown)->not->toBeNull()
            ->not->toBeInstanceOf(PermissionException::class)
            ->and($thrown->getMessage())->toContain('Failed to read the stream');
    } finally {
        fclose($source);
        fclose($sender);
        removeRangedReadRoot($root);
    }
});

/**
 * A stream that has nothing to give right now and is not at its end, like a timed out socket.
 */
class StalledStream
{
    /** @var resource|null */
    public mixed $context = null;

    public function stream_open(
        string $path,
        string $mode,
        int $options,
        ?string &$openedPath,
    ): bool {
        return true;
    }

    public function stream_read(
        int $count,
    ): string {
        return '';
    }

    public function stream_eof(): bool
    {
        return false;
    }

    /**
     * @return array<string, int>
     */
    public function stream_stat(): array
    {
        return [];
    }
}

it('throws when a stalled source ends the copy without a failed result', function (): void {
    stream_wrapper_register('marko-stalled', StalledStream::class);
    $root = sys_get_temp_dir() . '/marko-local-stream-' . bin2hex(random_bytes(8));
    $disk = new LocalFilesystem($root);
    $disk->write('data.txt', 'old contents');
    $source = fopen('marko-stalled://source', 'rb');

    try {
        expect(fn () => $disk->writeStream('data.txt', $source))
            ->toThrow(FilesystemException::class, 'Failed to read the stream')
            ->and(file_get_contents($root . '/data.txt'))->toBe('old contents')
            ->and(scandir($root))->toBe(['.', '..', 'data.txt']);
    } finally {
        fclose($source);
        stream_wrapper_unregister('marko-stalled');
        removeRangedReadRoot($root);
    }
});
