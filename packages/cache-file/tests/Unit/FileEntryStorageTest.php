<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Marko\Cache\Config\CacheConfig;
use Marko\Cache\File\Exceptions\FileCacheException;
use Marko\Cache\File\Storage\FileEntryStorage;
use Marko\Cache\Signer\CacheValueSigner;
use Marko\Core\Path\ProjectPaths;
use Marko\Encryption\Config\EncryptionConfig;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;

const FILE_ENTRY_STORAGE_TEST_SIGNING_KEY = 'file-entry-storage-test-signing-key';

function fileEntryStorageTestConfig(
    string $path,
): FakeConfigRepository {
    return new FakeConfigRepository([
        'cache.path' => $path,
        'cache.default_ttl' => 3600,
        'cache.driver' => 'file',
        'encryption.key' => FILE_ENTRY_STORAGE_TEST_SIGNING_KEY,
        'encryption.previous_keys' => [],
    ]);
}

function fileEntryStorageTestSigner(
    string $path,
): CacheValueSigner {
    return new CacheValueSigner(new EncryptionConfig(fileEntryStorageTestConfig($path)));
}

function fileEntryStorageTestStorage(
    string $path,
): FileEntryStorage {
    return new FileEntryStorage(
        new CacheConfig(fileEntryStorageTestConfig($path), new ProjectPaths()),
        new FakeClock(),
        fileEntryStorageTestSigner($path),
    );
}

function fileEntryStorageTestRemove(
    string $path,
): void {
    foreach (glob($path . '/*') ?: [] as $file) {
        unlink($file);
    }

    if (is_dir($path)) {
        rmdir($path);
    }
}

/**
 * The parent environment minus the variables that would make a child act as a
 * worker of the running paratest.
 *
 * @return array<string, string>
 */
function fileEntryStorageTestChildEnv(): array
{
    return array_filter(
        getenv(),
        fn (string $name): bool => !in_array($name, ['PARATEST', 'TEST_TOKEN', 'UNIQUE_TEST_TOKEN'], true)
            && !str_starts_with($name, 'PEST_PARALLEL'),
        ARRAY_FILTER_USE_KEY,
    );
}

/**
 * @param list<string> $arguments
 *
 * @return array{process: resource, stdout: resource, stderr: resource}
 */
function fileEntryStorageTestStart(
    string $fixture,
    array $arguments,
): array {
    $autoload = dirname((new ReflectionClass(ClassLoader::class))->getFileName(), 2) . '/autoload.php';

    $process = proc_open(
        [PHP_BINARY, dirname(__DIR__) . '/Fixtures/' . $fixture, $autoload, ...$arguments],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        fileEntryStorageTestChildEnv(),
    );

    expect($process)->toBeResource();

    return ['process' => $process, 'stdout' => $pipes[1], 'stderr' => $pipes[2]];
}

/**
 * Read one line from the child's stdout, waiting at most 10s for it to arrive.
 *
 * @param resource $stdout
 */
function fileEntryStorageTestReadLine(
    mixed $stdout,
): string {
    $read = [$stdout];
    $write = null;
    $except = null;

    stream_select($read, $write, $except, 10);

    return trim((string) fgets($stdout));
}

/**
 * @param array{process: resource, stdout: resource, stderr: resource} $child
 *
 * @return array{output: string, errors: string, exit: int}
 */
function fileEntryStorageTestFinish(
    array $child,
): array {
    $output = (string) stream_get_contents($child['stdout']);
    $errors = (string) stream_get_contents($child['stderr']);
    fclose($child['stdout']);
    fclose($child['stderr']);

    return ['output' => $output, 'errors' => $errors, 'exit' => proc_close($child['process'])];
}

/**
 * Leave the entry the way mutateLocked() does between ftruncate() and fwrite():
 * truncated and exclusively locked by another handle.
 *
 * @return resource
 */
function fileEntryStorageTestLockTruncated(
    string $filePath,
): mixed {
    $handle = fopen($filePath, 'c+');

    expect($handle)->toBeResource()
        ->and(flock($handle, LOCK_EX))->toBeTrue()
        ->and(ftruncate($handle, 0))->toBeTrue();

    return $handle;
}

beforeEach(function (): void {
    $this->cachePath = sys_get_temp_dir() . '/marko-entry-storage-test-' . bin2hex(random_bytes(8));
    $this->storage = fileEntryStorageTestStorage($this->cachePath);
});

afterEach(function (): void {
    fileEntryStorageTestRemove($this->cachePath);
});

it('does not delete an entry that is locked for rewriting', function (): void {
    $this->storage->write('counter', ['value' => 5, 'expires_at' => null, 'created_at' => 1]);
    $filePath = $this->storage->path('counter');
    $rewriter = fileEntryStorageTestLockTruncated($filePath);

    $reader = fileEntryStorageTestStart(
        'read-worker.php',
        [$this->cachePath, FILE_ENTRY_STORAGE_TEST_SIGNING_KEY, 'counter'],
    );

    expect(fileEntryStorageTestReadLine($reader['stdout']))->toBe('started');

    // The reader is now inside read(): give it time to (wrongly) unlink the file.
    $deadline = microtime(true) + 1.0;
    while (
        file_exists($filePath)
        && microtime(true) < $deadline
    ) {
        usleep(5000);
    }
    $survived = file_exists($filePath);

    $envelope = fileEntryStorageTestSigner($this->cachePath)
        ->wrap(serialize(['value' => 5, 'expires_at' => null, 'created_at' => 1]), 'counter');
    fwrite($rewriter, $envelope);
    flock($rewriter, LOCK_UN);
    fclose($rewriter);

    $result = fileEntryStorageTestFinish($reader);

    expect($survived)->toBeTrue(
        'read() unlinked an entry that was locked for rewriting: ' . $result['output'] . "\n" . $result['errors'],
    );
});

it('keeps a counter intact under concurrent increments and reads', function (): void {
    $perWorker = 300;
    $startAt = (string) (microtime(true) + 0.5);
    $workers = array_map(
        fn (): array => fileEntryStorageTestStart(
            'increment-worker.php',
            [$this->cachePath, FILE_ENTRY_STORAGE_TEST_SIGNING_KEY, 'counter', $startAt, (string) $perWorker],
        ),
        range(1, 2),
    );

    $seen = [];
    $running = true;

    while ($running) {
        $entry = $this->storage->read('counter');
        $seen[] = $entry['value'] ?? null;

        $running = false;
        foreach ($workers as $worker) {
            $running = $running
                || proc_get_status($worker['process'])['running'];
        }
    }

    $outputs = array_map(fileEntryStorageTestFinish(...), $workers);
    $errors = implode("\n", array_column($outputs, 'errors'));
    $firstValue = array_search(true, array_map(is_int(...), $seen), true);
    $afterFirst = $firstValue === false ? [] : array_slice($seen, $firstValue);

    expect(array_column($outputs, 'output'))->toBe(['done', 'done'], $errors)
        ->and(in_array(null, $afterFirst, true))->toBeFalse('a read missed an existing counter: ' . $errors)
        ->and($this->storage->read('counter')['value'])->toBe(2 * $perWorker, $errors);
});

it('still removes an entry whose signature does not verify', function (): void {
    $this->storage->write('planted', ['value' => 1, 'expires_at' => null, 'created_at' => 1]);
    $filePath = $this->storage->path('planted');
    file_put_contents($filePath, 'not a signed envelope');

    expect($this->storage->read('planted'))->toBeNull()
        ->and(file_exists($filePath))->toBeFalse();
});

it('still treats a missing entry as a miss', function (): void {
    expect($this->storage->read('absent'))->toBeNull()
        ->and(file_exists($this->storage->path('absent')))->toBeFalse();
});

it('returns the committed value when a read waits for a rewrite to finish', function (): void {
    $this->storage->write('counter', ['value' => 5, 'expires_at' => null, 'created_at' => 1]);
    $rewriter = fileEntryStorageTestLockTruncated($this->storage->path('counter'));

    $reader = fileEntryStorageTestStart(
        'read-worker.php',
        [$this->cachePath, FILE_ENTRY_STORAGE_TEST_SIGNING_KEY, 'counter'],
    );

    expect(fileEntryStorageTestReadLine($reader['stdout']))->toBe('started');

    // Let the reader reach read(): a reader that does not wait answers (MISS) at
    // once, which ends this wait early.
    $ready = [$reader['stdout']];
    $write = null;
    $except = null;
    stream_select($ready, $write, $except, 0, 500000);

    $envelope = fileEntryStorageTestSigner($this->cachePath)
        ->wrap(serialize(['value' => 6, 'expires_at' => null, 'created_at' => 1]), 'counter');
    fwrite($rewriter, $envelope);
    flock($rewriter, LOCK_UN);
    fclose($rewriter);

    $result = fileEntryStorageTestFinish($reader);

    expect($result['output'])->toBe('HIT:6', $result['errors']);
});

it('keeps the StreamException as previous when an entry cannot be written', function (): void {
    $dir = sys_get_temp_dir() . '/marko-cache-file-' . uniqid('', true);
    mkdir($dir, 0755, true);
    chmod($dir, 0555);
    $storage = fileEntryStorageTestStorage($dir);

    try {
        $storage->write('key', ['value' => 1, 'expires_at' => null, 'created_at' => 1]);
        $thrown = null;
    } catch (FileCacheException $e) {
        $thrown = $e;
    } finally {
        chmod($dir, 0755);
        fileEntryStorageTestRemove($dir);
    }

    expect($thrown)->toBeInstanceOf(FileCacheException::class)
        ->and($thrown->getPrevious())->toBeInstanceOf(StreamException::class)
        ->and($thrown->getContext())->toContain('Permission denied');
})->skip(fn () => function_exists('posix_geteuid')
    && posix_geteuid() === 0, 'root can write to any directory');

it('keeps the StreamException as previous when the temp file cannot be renamed into place', function (): void {
    $dir = sys_get_temp_dir() . '/marko-cache-file-' . uniqid('', true);
    mkdir($dir, 0755, true);
    $storage = fileEntryStorageTestStorage($dir);
    mkdir($storage->path('key'));
    $thrown = null;

    try {
        $storage->write('key', ['value' => 1, 'expires_at' => null, 'created_at' => 1]);
    } catch (FileCacheException $e) {
        $thrown = $e;
    } finally {
        rmdir($storage->path('key'));
        fileEntryStorageTestRemove($dir);
    }

    expect($thrown)->toBeInstanceOf(FileCacheException::class)
        ->and($thrown->getPrevious())->toBeInstanceOf(StreamException::class);
});

it('keeps the StreamException as previous when the cache directory cannot be created', function (): void {
    $base = sys_get_temp_dir() . '/marko-cache-file-' . uniqid('', true);
    file_put_contents($base, 'not a directory');
    $storage = fileEntryStorageTestStorage($base . '/cache');
    $thrown = null;

    try {
        $storage->write('key', ['value' => 1, 'expires_at' => null, 'created_at' => 1]);
    } catch (FileCacheException $e) {
        $thrown = $e;
    } finally {
        unlink($base);
    }

    expect($thrown)->toBeInstanceOf(FileCacheException::class)
        ->and($thrown->getPrevious())->toBeInstanceOf(StreamException::class);
});

it('keeps the StreamException as previous when a locked entry cannot be opened', function (): void {
    $dir = sys_get_temp_dir() . '/marko-cache-file-' . uniqid('', true);
    mkdir($dir, 0755, true);
    $storage = fileEntryStorageTestStorage($dir);
    mkdir($storage->path('key'));
    $thrown = null;

    try {
        $storage->mutateLocked('key', fn (?array $data): array => [null, true]);
    } catch (FileCacheException $e) {
        $thrown = $e;
    } finally {
        rmdir($storage->path('key'));
        fileEntryStorageTestRemove($dir);
    }

    expect($thrown)->toBeInstanceOf(FileCacheException::class)
        ->and($thrown->getPrevious())->toBeInstanceOf(StreamException::class);
});

it('raises no PHP error when delete cannot remove an entry', function (): void {
    $dir = sys_get_temp_dir() . '/marko-cache-file-' . uniqid('', true);
    mkdir($dir, 0755, true);
    $storage = fileEntryStorageTestStorage($dir);
    mkdir($storage->path('key'));
    $errors = [];
    set_error_handler(function (int $errno, string $errstr) use (&$errors): bool {
        $errors[] = $errstr;

        return true;
    });

    try {
        $deleted = $storage->delete('key');
    } finally {
        restore_error_handler();
        rmdir($storage->path('key'));
        fileEntryStorageTestRemove($dir);
    }

    expect($deleted)->toBeFalse()
        ->and($errors)->toBeEmpty();
});

it('treats an entry another process already removed as deleted', function (): void {
    $dir = sys_get_temp_dir() . '/marko-cache-file-' . uniqid('', true);
    mkdir($dir, 0755, true);
    $storage = fileEntryStorageTestStorage($dir);
    $storage->write('key', ['value' => 1, 'expires_at' => null, 'created_at' => 1]);
    $path = $storage->path('key');

    try {
        $result = $storage->mutateLocked('key', function (?array $data) use ($path): array {
            unlink($path);

            return [false, 'result'];
        });
    } finally {
        fileEntryStorageTestRemove($dir);
    }

    expect($result)->toBe('result');
});
