<?php

declare(strict_types=1);

use Marko\Config\ConfigRepository;
use Marko\Core\Path\ProjectPaths;
use Marko\Debugbar\Exceptions\DebugbarStorageException;
use Marko\Debugbar\Storage\DebugbarStorage;

function makeStorage(
    ?string $basePath = null,
): DebugbarStorage {
    $path = $basePath ?? sys_get_temp_dir().'/marko-debugbar-storage-test-'.bin2hex(random_bytes(4));

    $config = new ConfigRepository([
        'debugbar' => [
            'storage' => [
                'path' => $path.'/storage/debugbar',
                'max_files' => 100,
            ],
        ],
    ]);

    return new DebugbarStorage($config, new ProjectPaths($path));
}

function makeDataset(
    string $id,
): array {
    return [
        'id' => $id,
        'stored_at' => '2026-01-01T00:00:00+00:00',
        'profiler_url' => '/_debugbar/'.$id,
        'summary' => ['time' => 42.5, 'memory' => 16],
        'collectors' => [
            'messages' => ['messages' => array_fill(0, 100, ['message' => 'hello', 'level' => 'debug'])],
        ],
    ];
}

it('lists stored datasets without fully decoding every dataset file', function (): void {
    $storage = makeStorage();

    $id = str_pad('a', 12, 'a');
    $storage->put(makeDataset($id));

    // Corrupt the full dataset file so get() would return null
    $dir = $storage->directory();
    file_put_contents($dir.'/'.$id.'.json', 'CORRUPTED', LOCK_EX);

    // all() must still return the entry by reading the summary index, not the full file
    $items = $storage->all();

    expect($items)->toHaveCount(1)
        ->and($items[0]['id'])->toBe($id);
});

it('returns the same summary fields for each listed dataset', function (): void {
    $storage = makeStorage();

    $id = str_pad('b', 12, 'b');
    $storage->put(makeDataset($id));

    $items = $storage->all();

    expect($items)->toHaveCount(1)
        ->and($items[0])->toHaveKey('id')
        ->and($items[0])->toHaveKey('stored_at')
        ->and($items[0])->toHaveKey('profiler_url')
        ->and($items[0])->toHaveKey('summary')
        ->and($items[0])->toHaveKey('mtime')
        ->and($items[0]['id'])->toBe($id)
        ->and($items[0]['stored_at'])->toBe('2026-01-01T00:00:00+00:00')
        ->and($items[0]['profiler_url'])->toBe('/_debugbar/'.$id)
        ->and($items[0]['summary'])->toBe(['time' => 42.5, 'memory' => 16])
        ->and($items[0]['mtime'])->toBeInt();
});

it('orders listed datasets by most-recent first', function (): void {
    $storage = makeStorage();

    $idA = str_pad('c', 12, 'c');
    $idB = str_pad('d', 12, 'd');

    $storage->put(makeDataset($idA));
    sleep(1);
    $storage->put(makeDataset($idB));

    $items = $storage->all();

    expect($items)->toHaveCount(2)
        ->and($items[0]['id'])->toBe($idB)
        ->and($items[1]['id'])->toBe($idA);
});

it('writes profiles readable by the owner only inside an owner-only directory', function (): void {
    $previousUmask = umask(0002);

    try {
        $storage = makeStorage();
        $id = str_pad('e', 12, 'e');
        $storage->put(makeDataset($id));
    } finally {
        umask($previousUmask);
    }

    $directory = $storage->directory();
    clearstatcache();

    expect(fileperms($directory) & 0777)->toBe(0700)
        ->and(fileperms($directory.'/'.$id.'.json') & 0777)->toBe(0600)
        ->and(fileperms($directory.'/'.$id.'.summary.json') & 0777)->toBe(0600);
});

it('uses Windows drive and UNC storage paths unchanged', function (string $path): void {
    $config = new ConfigRepository(['debugbar' => ['storage' => ['path' => $path]]]);
    $storage = new DebugbarStorage($config, new ProjectPaths('/srv/app'));

    expect($storage->directory())->toBe($path);
})->with([
    'windows drive with backslash' => 'C:\\app\\storage\\debugbar',
    'windows drive with forward slash' => 'C:/app/storage/debugbar',
    'unc share' => '\\\\server\\share\\debugbar',
]);

it('resolves a relative storage path against the project base path', function (): void {
    $config = new ConfigRepository(['debugbar' => ['storage' => ['path' => 'storage/debugbar/']]]);
    $storage = new DebugbarStorage($config, new ProjectPaths('/srv/app'));

    expect($storage->directory())->toBe('/srv/app/storage/debugbar');
});

it('keeps the StreamException as previous when the storage directory cannot be created', function (): void {
    $base = sys_get_temp_dir().'/marko-debugbar-storage-test-'.bin2hex(random_bytes(8));
    mkdir($base);
    file_put_contents($base.'/storage', 'not a directory');

    try {
        makeStorage($base)->put(makeDataset(str_pad('c', 12, 'c')));
        $caught = null;
    } catch (DebugbarStorageException $caught) {
        // Expected: the caught exception is asserted below.
    } finally {
        unlink($base.'/storage');
        rmdir($base);
    }

    expect($caught)->toBeInstanceOf(DebugbarStorageException::class)
        ->and($caught->getPrevious())->toBeInstanceOf(StreamException::class);
});

it('names the reason and keeps the StreamException as previous when a profile cannot be written', function (): void {
    $base = sys_get_temp_dir().'/marko-debugbar-storage-test-'.bin2hex(random_bytes(8));
    $storage = makeStorage($base);
    $id = str_pad('d', 12, 'd');
    mkdir($storage->directory().'/'.$id.'.json', 0700, true);
    $caught = null;

    try {
        $storage->put(makeDataset($id));
    } catch (DebugbarStorageException $caught) {
        // Expected: the caught exception is asserted below.
    } finally {
        rmdir($storage->directory().'/'.$id.'.json');
        rmdir($storage->directory());
        rmdir($base.'/storage');
        rmdir($base);
    }

    expect($caught)->toBeInstanceOf(DebugbarStorageException::class)
        ->and($caught->getMessage())->toContain('directory')
        ->and($caught->getPrevious())->toBeInstanceOf(StreamException::class);
});

it('treats an unreadable profile as missing without raising a PHP error', function (): void {
    $storage = makeStorage();
    $id = str_pad('f', 12, 'f');
    $storage->put(makeDataset($id));
    $file = $storage->directory().'/'.$id.'.json';
    $errors = [];
    chmod($file, 0000);
    set_error_handler(function (int $errno, string $message) use (&$errors): bool {
        $errors[] = $message;

        return true;
    });

    try {
        $result = $storage->get($id);
    } finally {
        restore_error_handler();
        chmod($file, 0600);
    }

    expect($result)->toBeNull()
        ->and($errors)->toBeEmpty();
})->skip(fn () => function_exists('posix_geteuid')
    && posix_geteuid() === 0, 'root can read any file');

it('leaves an unreadable summary out of the list without raising a PHP error', function (): void {
    $storage = makeStorage();
    $id = str_pad('9', 12, '9');
    $storage->put(makeDataset($id));
    $file = $storage->directory().'/'.$id.'.summary.json';
    $errors = [];
    chmod($file, 0000);
    set_error_handler(function (int $errno, string $message) use (&$errors): bool {
        $errors[] = $message;

        return true;
    });

    try {
        $items = $storage->all();
    } finally {
        restore_error_handler();
        chmod($file, 0600);
    }

    expect($items)->toBeEmpty()
        ->and($errors)->toBeEmpty();
})->skip(fn () => function_exists('posix_geteuid')
    && posix_geteuid() === 0, 'root can read any file');

it('raises no PHP error when clear cannot remove a profile', function (): void {
    $storage = makeStorage();
    $id = str_pad('1', 12, '1');
    $storage->put(makeDataset($id));
    $directory = $storage->directory();
    $errors = [];
    chmod($directory, 0555);
    set_error_handler(function (int $errno, string $message) use (&$errors): bool {
        $errors[] = $message;

        return true;
    });

    try {
        $deleted = $storage->clear();
    } finally {
        restore_error_handler();
        chmod($directory, 0700);
    }

    expect($deleted)->toBe(0)
        ->and($errors)->toBeEmpty();
})->skip(fn () => function_exists('posix_geteuid')
    && posix_geteuid() === 0, 'root can remove files in any directory');

it('raises no PHP error when pruning cannot remove an old profile', function (): void {
    $base = sys_get_temp_dir().'/marko-debugbar-storage-test-'.bin2hex(random_bytes(8));
    $storage = new DebugbarStorage(
        new ConfigRepository(['debugbar' => ['storage' => ['path' => $base.'/debugbar', 'max_files' => 2]]]),
        new ProjectPaths($base),
    );
    $old = str_pad('a1', 12, 'a');
    $new = str_pad('b1', 12, 'b');
    $storage->put(makeDataset($old));
    $storage->put(makeDataset($new));
    $directory = $storage->directory();
    touch($directory.'/'.$old.'.json', time() - 100);
    $limited = new DebugbarStorage(
        new ConfigRepository(['debugbar' => ['storage' => ['path' => $base.'/debugbar', 'max_files' => 1]]]),
        new ProjectPaths($base),
    );
    $errors = [];
    chmod($directory, 0555);
    set_error_handler(function (int $errno, string $message) use (&$errors): bool {
        $errors[] = $message;

        return true;
    });

    try {
        $limited->put(makeDataset($new));
    } finally {
        restore_error_handler();
        chmod($directory, 0700);
    }

    expect($errors)->toBeEmpty()
        ->and(is_file($directory.'/'.$old.'.json'))->toBeTrue();
})->skip(fn () => function_exists('posix_geteuid')
    && posix_geteuid() === 0, 'root can remove files in any directory');
