<?php

declare(strict_types=1);

use Marko\Filesystem\Exceptions\FilesystemException;
use Marko\Filesystem\Exceptions\UploadException;
use Marko\Filesystem\Exceptions\UploadNotFoundException;
use Marko\Filesystem\Local\Exceptions\UploadLockedException;
use Marko\Filesystem\Local\Tests\Support\CallbackStream;
use Marko\Filesystem\Local\Tests\Support\FailingStateStream;
use Marko\Filesystem\Local\Upload\LocalUploadStore;
use Marko\Filesystem\Values\UploadSession;
use Marko\Testing\Fake\FakeClock;

/** @var list<string> $uploadStoreRoots */
$uploadStoreRoots = [];

function removeUploadStoreRoot(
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

function uploadStoreRoot(): string
{
    global $uploadStoreRoots;

    $root = sys_get_temp_dir() . '/marko-upload-store-' . bin2hex(random_bytes(8));
    mkdir($root, 0700, true);
    $uploadStoreRoots[] = $root;

    return $root;
}

/**
 * @return resource
 */
function uploadSource(
    string $contents,
): mixed {
    $stream = fopen('php://memory', 'r+b');
    fwrite($stream, $contents);
    rewind($stream);

    return $stream;
}

function uploadStore(
    string $root,
    ?FakeClock $clock = null,
): LocalUploadStore {
    return new LocalUploadStore($root, $clock ?? new FakeClock('2026-12-17 10:00:00'));
}

/**
 * @param resource $handle
 */
function uploadContents(
    mixed $handle,
): string {
    return stream_get_contents($handle);
}

afterEach(function (): void {
    global $uploadStoreRoots;

    foreach ($uploadStoreRoots as $root) {
        removeUploadStoreRoot($root);
    }

    $uploadStoreRoots = [];
});

it('puts parts that arrive in any order together in one file', function (): void {
    $store = uploadStore(uploadStoreRoot());
    $session = $store->create('videos/clip.bin', 10, 4);

    $store->writePart($session, 3, uploadSource('ij'));
    $store->writePart($session, 1, uploadSource('abcd'));
    $store->writePart($session, 2, uploadSource('efgh'));

    $stored = null;
    $store->complete($session, function (mixed $handle) use (&$stored): void {
        $stored = uploadContents($handle);
    });

    expect($stored)->toBe('abcdefghij');
});

it('refuses to complete an upload with missing parts', function (): void {
    $store = uploadStore(uploadStoreRoot());
    $session = $store->create('videos/clip.bin', 10, 4);
    $store->writePart($session, 1, uploadSource('abcd'));
    $store->writePart($session, 3, uploadSource('ij'));
    $stored = [];
    $keep = function (mixed $handle) use (&$stored): void {
        $stored[] = uploadContents($handle);
    };

    try {
        $store->complete($session, $keep);
        $failure = null;
    } catch (UploadException $e) {
        $failure = $e;
    }

    $store->writePart($session, 2, uploadSource('efgh'));
    $store->complete($session, $keep);

    expect($failure)->toBeInstanceOf(UploadException::class)
        ->and($failure->getMessage())->toContain('parts missing: 2')
        ->and($stored)->toBe(['abcdefghij']);
});

it('does not count a part that was written short or failed', function (): void {
    $store = uploadStore(uploadStoreRoot());
    $session = $store->create('videos/clip.bin', 10, 4);
    $store->writePart($session, 1, uploadSource('abcd'));
    $store->writePart($session, 2, uploadSource('efgh'));
    $store->writePart($session, 3, uploadSource('ij'));
    $stored = [];
    $keep = function (mixed $handle) use (&$stored): void {
        $stored[] = uploadContents($handle);
    };

    try {
        $store->writePart($session, 1, uploadSource('ab'));
        $shortWrite = null;
    } catch (UploadException $e) {
        $shortWrite = $e;
    }

    try {
        $store->complete($session, $keep);
        $completion = null;
    } catch (UploadException $e) {
        $completion = $e;
    }

    $store->writePart($session, 1, uploadSource('abcd'));
    $store->complete($session, $keep);

    expect($shortWrite)->toBeInstanceOf(UploadException::class)
        ->and($shortWrite->getMessage())->toContain('part 1 has 2 bytes, expected 4')
        ->and($completion)->toBeInstanceOf(UploadException::class)
        ->and($completion->getMessage())->toContain('parts missing: 1')
        ->and($stored)->toBe(['abcdefghij']);
});

it('never writes past its own part', function (): void {
    $store = uploadStore(uploadStoreRoot());
    $session = $store->create('videos/clip.bin', 10, 4);
    $store->writePart($session, 2, uploadSource('efgh'));
    $store->writePart($session, 3, uploadSource('ij'));

    $store->writePart($session, 1, uploadSource('abcdXXXXXXXXXXXXXXXX'));

    $stored = null;
    $store->complete($session, function (mixed $handle) use (&$stored): void {
        $stored = uploadContents($handle);
    });

    expect($stored)->toBe('abcdefghij');
});

it('refuses a second writer for the same part, and any part while the upload completes', function (): void {
    $store = uploadStore(uploadStoreRoot());
    $session = $store->create('videos/clip.bin', 10, 4);
    $refusals = [];
    $attempt = function (Closure $call) use (&$refusals): void {
        try {
            $call();
            $refusals[] = null;
        } catch (UploadLockedException $e) {
            $refusals[] = $e;
        }
    };

    $store->writePart($session, 1, CallbackStream::open('abcd', function () use ($store, $session, $attempt): void {
        $attempt(fn () => $store->writePart($session, 1, uploadSource('abcd')));
        $attempt(fn () => $store->complete($session, fn (mixed $handle) => null));
        $store->writePart($session, 2, uploadSource('efgh'));
    }));
    $store->writePart($session, 3, uploadSource('ij'));
    $store->complete($session, function () use ($store, $session, $attempt): void {
        $attempt(fn () => $store->writePart($session, 1, uploadSource('abcd')));
        $attempt(fn () => $store->complete($session, fn (mixed $handle) => null));
    });

    expect($refusals)->toHaveCount(4)
        ->each->toBeInstanceOf(UploadLockedException::class);
});

it('refuses an upload id that is not one of its own', function (): void {
    $base = uploadStoreRoot();
    mkdir($base . '/state', 0700);
    mkdir($base . '/outside', 0700);
    file_put_contents(
        $base . '/outside/manifest.json',
        json_encode(['path' => 'secret.bin', 'size' => 10, 'partSize' => 4]),
    );
    $store = uploadStore($base . '/state');
    $created = $store->create('videos/clip.bin', 10, 4);
    $unknownId = str_repeat('0', 32);
    $refused = [];

    foreach (['../outside', $created->id . "\n", $unknownId, ''] as $id) {
        try {
            $store->session($id);
            $refused[] = null;
        } catch (UploadNotFoundException $e) {
            $refused[] = $e;
        }
    }

    $forged = new UploadSession('secret.bin', '../outside', 10, 4);

    expect($refused)->each->toBeInstanceOf(UploadNotFoundException::class)
        ->and(fn () => $store->writePart($forged, 1, uploadSource('abcd')))
        ->toThrow(UploadNotFoundException::class)
        ->and(fn () => $store->complete($forged, fn (mixed $handle) => null))
        ->toThrow(UploadNotFoundException::class)
        ->and($store->session($created->id))->toEqual($created);
});

it('refuses a session that differs from the manifest', function (): void {
    $store = uploadStore(uploadStoreRoot());
    $created = $store->create('videos/clip.bin', 10, 4);
    $other = new UploadSession('videos/other.bin', $created->id, 10, 4);
    $larger = new UploadSession('videos/clip.bin', $created->id, 12, 4);
    $wider = new UploadSession('videos/clip.bin', $created->id, 10, 5);

    expect(fn () => $store->assertMatches($created))->not->toThrow(UploadException::class)
        ->and(fn () => $store->assertMatches($other))->toThrow(UploadException::class)
        ->and(fn () => $store->assertMatches($larger))->toThrow(UploadException::class)
        ->and(fn () => $store->assertMatches($wider))->toThrow(UploadException::class)
        ->and(fn () => $store->writePart($wider, 1, uploadSource('abcde')))->toThrow(UploadException::class)
        ->and(fn () => $store->complete($larger, fn (mixed $handle) => null))->toThrow(UploadException::class);
});

it('removes an upload when it is completed or aborted', function (): void {
    $state = uploadStoreRoot();
    $store = uploadStore($state);
    $completed = $store->create('videos/clip.bin', 10, 4);
    $aborted = $store->create('videos/other.bin', 10, 4);
    $failing = $store->create('videos/failing.bin', 4, 4);
    $busy = $store->create('videos/busy.bin', 4, 4);
    $store->writePart($completed, 1, uploadSource('abcd'));
    $store->writePart($completed, 2, uploadSource('efgh'));
    $store->writePart($completed, 3, uploadSource('ij'));
    $store->writePart($failing, 1, uploadSource('abcd'));
    $store->writePart($busy, 1, uploadSource('abcd'));

    $store->complete($completed, fn (mixed $handle) => null);
    $store->remove($aborted->id);
    $store->remove($aborted->id);

    try {
        $store->complete($failing, fn (mixed $handle) => throw new RuntimeException('disk full'));
        $failure = null;
    } catch (RuntimeException $e) {
        $failure = $e;
    }

    $abortDuringStore = null;
    $store->complete($busy, function () use ($store, $busy, &$abortDuringStore): void {
        try {
            $store->remove($busy->id);
        } catch (UploadLockedException $e) {
            $abortDuringStore = $e;
        }
    });

    expect(fn () => $store->session($completed->id))->toThrow(UploadNotFoundException::class)
        ->and(fn () => $store->session($aborted->id))->toThrow(UploadNotFoundException::class)
        ->and($failure?->getMessage())->toBe('disk full')
        ->and($store->session($failing->id))->toEqual($failing)
        ->and($abortDuringStore)->toBeInstanceOf(UploadLockedException::class)
        ->and(fn () => $store->session($busy->id))->toThrow(UploadNotFoundException::class)
        ->and(scandir($state))->toHaveCount(3);
});

it('completes when the file is stored but the upload cannot be removed', function (): void {
    $state = uploadStoreRoot();
    $store = uploadStore($state);
    $unrenamed = $store->create('videos/clip.bin', 4, 4);
    $undeleted = $store->create('videos/other.bin', 4, 4);
    $store->writePart($unrenamed, 1, uploadSource('abcd'));
    $store->writePart($undeleted, 1, uploadSource('abcd'));
    $stored = [];

    try {
        $store->complete($unrenamed, function (mixed $handle) use ($state, &$stored): void {
            $stored[] = uploadContents($handle);
            chmod($state, 0500);
        });
    } finally {
        chmod($state, 0700);
    }

    try {
        $store->complete($undeleted, function (mixed $handle) use ($state, $undeleted, &$stored): void {
            $stored[] = uploadContents($handle);
            chmod($state . '/' . $undeleted->id, 0500);
        });
    } finally {
        chmod($state . '/' . $undeleted->id . '.removed', 0700);
    }

    expect($stored)->toBe(['abcd', 'abcd'])
        ->and($store->session($unrenamed->id))->toEqual($unrenamed)
        ->and(fn () => $store->session($undeleted->id))->toThrow(UploadNotFoundException::class);
})->skip(posix_geteuid() === 0, 'A superuser ignores directory permissions');

it('keeps nothing of a part that was being written when the upload was aborted', function (): void {
    $state = uploadStoreRoot();
    $store = uploadStore($state);
    $session = $store->create('videos/clip.bin', 10, 4);

    $store->writePart($session, 1, CallbackStream::open('abcd', function () use ($store, $session): void {
        $store->remove($session->id);
    }));

    $next = $store->create('videos/next.bin', 10, 4);

    expect(fn () => $store->session($session->id))->toThrow(UploadNotFoundException::class)
        ->and(array_values(array_diff(scandir($state), ['.', '..'])))->toBe([$next->id]);
});

it('removes uploads idle for more than seven days when a new one begins', function (): void {
    $base = uploadStoreRoot();
    $state = $base . '/state';
    mkdir($state, 0700);
    mkdir($base . '/outside', 0700);
    file_put_contents($base . '/outside/keep.txt', 'keep');
    $clock = new FakeClock('2026-12-17 10:00:00');
    $store = uploadStore($state, $clock);
    $idle = $store->create('videos/idle.bin', 4, 4);
    $touched = $store->create('videos/touched.bin', 4, 4);
    $writing = $store->create('videos/writing.bin', 4, 4);
    $refreshed = $store->create('videos/refreshed.bin', 4, 4);
    $completing = $store->create('videos/completing.bin', 4, 4);
    $store->writePart($completing, 1, uploadSource('abcd'));
    $clock->travel('+1 day');
    $sevenDays = $store->create('videos/seven-days.bin', 4, 4);
    $clock->travel('+5 days');
    $store->touch($touched->id);
    $store->writePart($refreshed, 1, uploadSource('abcd'));
    $clock->travel('+2 days');
    $staleHalfMade = str_repeat('e', 32);
    $freshHalfMade = str_repeat('f', 32);
    mkdir($state . '/' . $staleHalfMade, 0700);
    touch($state . '/' . $staleHalfMade, (new DateTimeImmutable('2026-12-17 10:00:00'))->getTimestamp());
    mkdir($state . '/' . $freshHalfMade, 0700);
    touch($state . '/' . $freshHalfMade, $clock->now()->getTimestamp());
    mkdir($state . '/' . str_repeat('c', 32) . '.removed', 0700);
    file_put_contents($state . '/' . str_repeat('c', 32) . '.removed/data', 'left over');
    mkdir($state . '/foreign', 0700);
    file_put_contents($state . '/notes.txt', 'notes');
    symlink($base . '/outside', $state . '/' . str_repeat('d', 32));
    symlink($base . '/outside', $state . '/' . str_repeat('a', 32) . '.removed');
    $unknown = str_repeat('0', 32);
    $next = null;
    $entries = [];

    $store->writePart(
        $writing,
        1,
        CallbackStream::open('abcd', function () use ($store, $completing, $state, &$next, &$entries): void {
            $store->complete($completing, function () use ($store, $state, &$next, &$entries): void {
                $next = $store->create('videos/next.bin', 4, 4);
                $entries = array_values(array_diff(scandir($state), ['.', '..']));
            });
        }),
    );

    expect($entries)->toContain(
        $touched->id,
        $writing->id,
        $completing->id,
        $refreshed->id,
        $sevenDays->id,
        $next->id,
        'foreign',
        'notes.txt',
        $freshHalfMade,
        str_repeat('d', 32),
        str_repeat('a', 32) . '.removed',
    )
        ->not->toContain($idle->id, $staleHalfMade, str_repeat('c', 32) . '.removed')
        ->and(file_get_contents($base . '/outside/keep.txt'))->toBe('keep')
        ->and(fn () => $store->touch($unknown))->toThrow(UploadNotFoundException::class)
        ->and(file_exists($state . '/' . $unknown))->toBeFalse();
});

it('keeps an upload private to its owner', function (): void {
    $previous = umask(0022);

    try {
        $state = uploadStoreRoot() . '/state';
        $store = uploadStore($state);
        $session = $store->create('videos/clip.bin', 4, 4);
        $store->writePart($session, 1, uploadSource('abcd'));
        $directory = $state . '/' . $session->id;
        $modes = [];

        foreach ([$state, $directory] as $path) {
            $modes[$path] = fileperms($path) & 0777;
        }

        foreach (['manifest.json', 'lock', 'data', 'part-1'] as $file) {
            $modes[$file] = fileperms($directory . '/' . $file) & 0777;
        }
    } finally {
        umask($previous);
    }

    expect($modes)->toBe([
        $state => 0700,
        $directory => 0700,
        'manifest.json' => 0600,
        'lock' => 0600,
        'data' => 0600,
        'part-1' => 0600,
    ]);
});

it('treats an upload that finished in the meantime as unknown', function (): void {
    $store = uploadStore(uploadStoreRoot());
    $session = $store->create('videos/clip.bin', 4, 4);
    $store->writePart($session, 1, uploadSource('abcd'));
    $store->complete($session, fn (mixed $handle) => null);

    expect(fn () => $store->writePart($session, 1, uploadSource('abcd')))->toThrow(UploadNotFoundException::class)
        ->and(fn () => $store->complete($session, fn (mixed $handle) => null))->toThrow(UploadNotFoundException::class)
        ->and(fn () => $store->touch($session->id))->toThrow(UploadNotFoundException::class);
});

it('fails loudly with a plain filesystem error when the stored state is damaged', function (): void {
    $state = uploadStoreRoot();
    $store = uploadStore($state);
    $corrupt = $store->create('videos/corrupt.bin', 4, 4);
    $short = $store->create('videos/short.bin', 8, 4);
    $store->writePart($short, 1, uploadSource('abcd'));
    $store->writePart($short, 2, uploadSource('efgh'));
    file_put_contents($state . '/' . $corrupt->id . '/manifest.json', '{not json');
    file_put_contents($state . '/' . $short->id . '/data', 'abcd');
    $failures = [];

    foreach ([
        fn () => $store->session($corrupt->id),
        fn () => $store->complete($short, fn (mixed $handle) => null),
    ] as $call) {
        try {
            $call();
            $failures[] = null;
        } catch (FilesystemException $e) {
            $failures[] = $e;
        }
    }

    expect($failures[0])->toBeInstanceOf(FilesystemException::class)
        ->not->toBeInstanceOf(UploadException::class)
        ->and($failures[0]->getMessage())->toContain('decode the manifest')
        ->and($failures[1])->toBeInstanceOf(FilesystemException::class)
        ->not->toBeInstanceOf(UploadException::class)
        ->and($failures[1]->getMessage())->toContain('the data file has 4 bytes, expected 8')
        ->and($store->session($short->id))->toEqual($short);
});

it('refuses a part number outside the upload before it touches any file', function (): void {
    $state = uploadStoreRoot();
    $store = uploadStore($state);
    $session = $store->create('videos/clip.bin', 10, 4);

    expect(fn () => $store->writePart($session, 99, uploadSource('abcd')))->toThrow(UploadException::class)
        ->and(scandir($state . '/' . $session->id))->toBe(['.', '..', 'lock', 'manifest.json']);
});

it('releases the part when a write fails, while the exception is still held', function (): void {
    $previous = ini_set('zend.exception_ignore_args', '0');
    $store = uploadStore(uploadStoreRoot());
    $session = $store->create('videos/clip.bin', 4, 4);

    try {
        $store->writePart($session, 1, CallbackStream::open('abcd', function (): never {
            throw new RuntimeException('the client went away');
        }));
        $held = null;
    } catch (RuntimeException $e) {
        $held = $e;
    } finally {
        ini_set('zend.exception_ignore_args', $previous);
    }

    $store->writePart($session, 1, uploadSource('abcd'));

    expect($held)->toBeInstanceOf(RuntimeException::class)
        ->and($store->complete($session, fn (mixed $handle) => null))->toBeNull();
});

it(
    'fails to begin an upload when its state cannot be written',
    function (string $failing, string $subject, string $reason): void {
        $root = uploadStoreRoot();
        file_put_contents($root . '/not-a-directory', 'x');
        $state = $failing === 'file'
            ? $root . '/not-a-directory/state'
            : FailingStateStream::directory([$failing]);
        $store = uploadStore($state);

        try {
            $store->create('videos/clip.bin', 4, 4);
            $failure = null;
        } catch (FilesystemException $e) {
            $failure = $e;
        }

        expect($failure)->toBeInstanceOf(FilesystemException::class)
            ->and($failure->getMessage())->toContain($subject)
            ->and($failure->getMessage())->toContain($reason);
    },
)->with([
    'a state directory below a file' => ['file', 'not-a-directory/state', 'Not a directory'],
    'a directory that cannot be made' => ['mkdir', 'marko-failing-state://state/', 'mkdir'],
    'a file that is written short' => ['write', 'manifest.json', 'free disk space'],
]);

it('fails to abort an upload when its state cannot be renamed', function (): void {
    $id = str_repeat('a', 32);
    $store = uploadStore(FailingStateStream::directory(['rename']));

    expect(fn () => $store->remove($id))->toThrow(FilesystemException::class, "Cannot remove upload '$id'");
});

it('begins an upload while an idle one disappears', function (): void {
    // The directory of the idle upload is found, then gone when its age is read.
    $store = uploadStore(FailingStateStream::directory(['vanishing']));

    $session = $store->create('videos/clip.bin', 4, 4);

    expect($session->path)->toBe('videos/clip.bin');
});

it('begins an upload while another process clears the same leftovers', function (): void {
    $state = uploadStoreRoot();
    $leftover = $state . '/' . str_repeat('c', 32) . '.removed';
    mkdir($leftover, 0700);
    chmod($leftover, 0000);
    $store = uploadStore($state);

    try {
        $session = $store->create('videos/clip.bin', 4, 4);
    } finally {
        if (is_dir($leftover)) {
            chmod($leftover, 0700);
        }
    }

    expect($store->session($session->id))->toEqual($session);
})->skip(posix_geteuid() === 0, 'A superuser ignores directory permissions');
