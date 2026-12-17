<?php

declare(strict_types=1);

use Marko\Core\Path\ProjectPaths;
use Marko\Session\Config\SessionConfig;
use Marko\Session\Contracts\SessionHandlerInterface;
use Marko\Session\File\Exceptions\InsecureSessionPathException;
use Marko\Session\File\Exceptions\SessionWriteException;
use Marko\Session\File\Handler\FileSessionHandler;
use Marko\Session\SessionIdGenerator;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;

/**
 * Stream wrapper that simulates a partial write (writes fewer bytes than requested).
 *
 * @noinspection PhpUnused - Used via stream_wrapper_register
 */
class PartialWriteStream
{
    /** @noinspection PhpUnused */
    public mixed $context = null;

    public function stream_open(
        string $path,
        string $mode,
        int $options,
        ?string &$opened_path,
    ): bool {
        return true;
    }

    public function stream_write(
        string $data,
    ): false {
        // Simulate a failed write — return false so fwrite returns false
        return false;
    }

    public function stream_truncate(
        int $new_size,
    ): bool {
        return true;
    }

    public function stream_lock(
        int $operation,
    ): bool {
        return true;
    }

    public function stream_stat(): mixed
    {
        return false;
    }

    public function stream_eof(): bool
    {
        return true;
    }

    public function stream_close(): void {}

    public function stream_metadata(
        string $path,
        int $option,
        mixed $value,
    ): bool {
        return true;
    }

    public function mkdir(
        string $path,
        int $mode,
        int $options,
    ): bool {
        return true;
    }

    public function url_stat(
        string $path,
        int $flags,
    ): mixed {
        return false;
    }
}

/**
 * Stream wrapper that simulates ftruncate failure.
 *
 * @noinspection PhpUnused - Used via stream_wrapper_register
 */
class FailTruncateStream
{
    /** @noinspection PhpUnused */
    public mixed $context = null;

    public function stream_open(
        string $path,
        string $mode,
        int $options,
        ?string &$opened_path,
    ): bool {
        return true;
    }

    public function stream_write(
        string $data,
    ): int {
        return strlen($data);
    }

    public function stream_truncate(
        int $new_size,
    ): bool {
        // Simulate ftruncate failure
        return false;
    }

    public function stream_lock(
        int $operation,
    ): bool {
        return true;
    }

    public function stream_stat(): mixed
    {
        return false;
    }

    public function stream_eof(): bool
    {
        return true;
    }

    public function stream_close(): void {}

    public function stream_metadata(
        string $path,
        int $option,
        mixed $value,
    ): bool {
        return true;
    }

    public function mkdir(
        string $path,
        int $mode,
        int $options,
    ): bool {
        return true;
    }

    public function url_stat(
        string $path,
        int $flags,
    ): mixed {
        return false;
    }
}

/**
 * Stream wrapper that maps race-session:// paths to real files. The first
 * exclusive lock removes the underlying file, standing for a request that
 * removed the session while this one was waiting for the lock. With
 * $removeOnFirstSharedLock the first shared lock does the same.
 *
 * @noinspection PhpUnused - Used via stream_wrapper_register
 */
class RaceSessionStream
{
    public const string SCHEME = 'race-session';

    public static bool $removeOnFirstLock = true;

    public static bool $removeOnFirstSharedLock = false;

    /** @var list<string> */
    public static array $events = [];

    /** @noinspection PhpUnused */
    public mixed $context = null;

    /** @var resource */
    private $real;

    private string $realPath = '';

    public static function reset(): void
    {
        self::$removeOnFirstLock = true;
        self::$removeOnFirstSharedLock = false;
        self::$events = [];
    }

    public function stream_open(
        string $path,
        string $mode,
        int $options,
        ?string &$opened_path,
    ): bool {
        $this->realPath = self::realPath($path);
        $real = file_exists($this->realPath)
            ? fopen($this->realPath, $mode)
            : false;

        if ($real === false) {
            return false;
        }

        $this->real = $real;

        return true;
    }

    public function stream_lock(
        int $operation,
    ): bool {
        if (($operation & LOCK_UN) === LOCK_UN) {
            self::$events[] = 'unlock';

            return flock($this->real, LOCK_UN);
        }

        self::$events[] = 'lock';
        $result = flock($this->real, $operation);

        if (
            self::$removeOnFirstLock
            && ($operation & LOCK_EX) === LOCK_EX
        ) {
            self::$removeOnFirstLock = false;
            unlink($this->realPath);
        }

        if (
            self::$removeOnFirstSharedLock
            && ($operation & LOCK_SH) === LOCK_SH
        ) {
            self::$removeOnFirstSharedLock = false;
            unlink($this->realPath);
        }

        return $result;
    }

    public function stream_read(
        int $count,
    ): string|false {
        return fread($this->real, $count);
    }

    public function stream_write(
        string $data,
    ): int|false {
        return fwrite($this->real, $data);
    }

    public function stream_truncate(
        int $new_size,
    ): bool {
        return ftruncate($this->real, $new_size);
    }

    public function stream_eof(): bool
    {
        return feof($this->real);
    }

    public function stream_stat(): array|false
    {
        return fstat($this->real);
    }

    public function stream_close(): void
    {
        fclose($this->real);
    }

    public function stream_metadata(
        string $path,
        int $option,
        mixed $value,
    ): bool {
        $real = self::realPath($path);

        return match ($option) {
            STREAM_META_TOUCH => touch($real, ...$value),
            STREAM_META_ACCESS => chmod($real, $value),
            default => false,
        };
    }

    public function unlink(
        string $path,
    ): bool {
        self::$events[] = 'unlink';

        return unlink(self::realPath($path));
    }

    public function url_stat(
        string $path,
        int $flags,
    ): array|false {
        $real = self::realPath($path);

        return file_exists($real)
            ? stat($real)
            : false;
    }

    private static function realPath(
        string $path,
    ): string {
        return substr($path, strlen(self::SCHEME . '://'));
    }
}

function createRaceHandler(
    string $directory,
    FakeClock $clock,
): FileSessionHandler {
    return new FileSessionHandler(
        createSessionConfig(RaceSessionStream::SCHEME . '://' . $directory),
        $clock,
        new ProjectPaths(sys_get_temp_dir()),
        new SessionIdGenerator(),
    );
}

function getSessionTestPath(): string
{
    return sys_get_temp_dir() . '/marko-session-test-' . bin2hex(random_bytes(8));
}

function cleanupSessionTestPath(
    string $path,
): void {
    if (!is_dir($path)) {
        return;
    }

    $files = glob($path . '/*');
    if ($files !== false) {
        foreach ($files as $file) {
            unlink($file);
        }
    }
    rmdir($path);
}

function createSessionConfig(
    string $path,
): SessionConfig {
    $configRepo = new FakeConfigRepository([
        'session.path' => $path,
        'session.lifetime' => 60,
    ]);

    return new SessionConfig($configRepo);
}

beforeEach(function (): void {
    $this->sessionPath = getSessionTestPath();
    $this->clock = new FakeClock('2026-01-01 12:00:00 UTC');
    $this->handler = new FileSessionHandler(
        createSessionConfig($this->sessionPath),
        $this->clock,
        new ProjectPaths(sys_get_temp_dir()),
        new SessionIdGenerator(),
    );
});

afterEach(function (): void {
    cleanupSessionTestPath($this->sessionPath);
});

it('implements SessionHandlerInterface', function (): void {
    expect($this->handler)->toBeInstanceOf(SessionHandlerInterface::class);
});

it('creates new session ids with the session id generator', function (): void {
    $generator = new readonly class () extends SessionIdGenerator
    {
        public function generate(): string
        {
            return 'fixedidfromgenerator0123456789ab';
        }
    };
    $handler = new FileSessionHandler(
        createSessionConfig($this->sessionPath),
        $this->clock,
        new ProjectPaths(sys_get_temp_dir()),
        $generator,
    );

    expect($handler->create_sid())->toBe('fixedidfromgenerator0123456789ab');
});

it('creates directory on open', function (): void {
    $this->handler->open($this->sessionPath, 'PHPSESSID');

    expect(is_dir($this->sessionPath))->toBeTrue();
});

it('uses a UNC session path as given instead of prefixing the project root', function (): void {
    // On a non-Windows host the UNC path is a plain relative directory name, so
    // using it as given lands in the cwd rather than under the project root.
    $workDir = getSessionTestPath();
    mkdir($workDir);
    $uncPath = '\\\\server\\share\\sessions';
    $handler = new FileSessionHandler(
        createSessionConfig($uncPath),
        $this->clock,
        new ProjectPaths('/nonexistent-project-root'),
        new SessionIdGenerator(),
    );
    $originalCwd = getcwd();
    chdir($workDir);

    try {
        $handler->open($uncPath, 'PHPSESSID');
    } finally {
        chdir($originalCwd);
    }

    expect(is_dir($workDir . '/' . $uncPath))->toBeTrue();

    rmdir($workDir . '/' . $uncPath);
    rmdir($workDir);
});

it('returns true on open', function (): void {
    expect($this->handler->open($this->sessionPath, 'PHPSESSID'))->toBeTrue();
});

it('returns true on close', function (): void {
    expect($this->handler->close())->toBeTrue();
});

it('returns empty string for missing session', function (): void {
    $this->handler->open($this->sessionPath, 'PHPSESSID');

    expect($this->handler->read('nonexistent'))->toBe('');
});

it('writes and reads session data', function (): void {
    $this->handler->open($this->sessionPath, 'PHPSESSID');

    $this->handler->write('test-session-id', 'session_data');

    expect($this->handler->read('test-session-id'))->toBe('session_data');
});

it('writes session file with correct prefix', function (): void {
    $this->handler->open($this->sessionPath, 'PHPSESSID');

    $this->handler->write('abc123', 'data');

    expect(file_exists($this->sessionPath . '/sess_abc123'))->toBeTrue();
});

it('destroys session file', function (): void {
    $this->handler->open($this->sessionPath, 'PHPSESSID');
    $this->handler->write('to-delete', 'data');

    $result = $this->handler->destroy('to-delete');

    expect($result)->toBeTrue()
        ->and(file_exists($this->sessionPath . '/sess_to-delete'))->toBeFalse();
});

it('returns true when destroying nonexistent session', function (): void {
    $this->handler->open($this->sessionPath, 'PHPSESSID');

    expect($this->handler->destroy('nonexistent'))->toBeTrue();
});

it('garbage collects expired sessions', function (): void {
    $this->handler->open($this->sessionPath, 'PHPSESSID');

    // Create a session file
    $this->handler->write('old-session', 'data');
    $sessionFile = $this->sessionPath . '/sess_old-session';

    // Set modification time to past
    touch($sessionFile, $this->clock->now()->getTimestamp() - 3700);

    $count = $this->handler->gc(3600);

    expect($count)->toBe(1)
        ->and(file_exists($sessionFile))->toBeFalse();
});

it('does not garbage collect active sessions', function (): void {
    $this->handler->open($this->sessionPath, 'PHPSESSID');

    $this->handler->write('active-session', 'data');

    $count = $this->handler->gc(3600);

    expect($count)->toBe(0)
        ->and(file_exists($this->sessionPath . '/sess_active-session'))->toBeTrue();
});

it('garbage collects only files older than max lifetime relative to the clock', function (): void {
    $this->handler->open($this->sessionPath, 'PHPSESSID');
    $this->handler->write('aging-session', 'data');
    $sessionFile = $this->sessionPath . '/sess_aging-session';
    touch($sessionFile, $this->clock->now()->getTimestamp() - 100);

    $countBefore = $this->handler->gc(3600);
    $this->clock->travel('+1 hour');
    $countAfter = $this->handler->gc(3600);

    expect($countBefore)->toBe(0)
        ->and($countAfter)->toBe(1)
        ->and(file_exists($sessionFile))->toBeFalse();
});

it('keeps files exactly at the max lifetime boundary', function (): void {
    $this->handler->open($this->sessionPath, 'PHPSESSID');
    $this->handler->write('boundary-session', 'data');
    $this->handler->write('expired-session', 'data');
    $now = $this->clock->now()->getTimestamp();
    touch($this->sessionPath . '/sess_boundary-session', $now - 3600);
    touch($this->sessionPath . '/sess_expired-session', $now - 3601);

    $count = $this->handler->gc(3600);

    expect($count)->toBe(1)
        ->and(file_exists($this->sessionPath . '/sess_boundary-session'))->toBeTrue()
        ->and(file_exists($this->sessionPath . '/sess_expired-session'))->toBeFalse();
});

it('handles concurrent reads', function (): void {
    $this->handler->open($this->sessionPath, 'PHPSESSID');
    $this->handler->write('concurrent', 'original-data');

    $data1 = $this->handler->read('concurrent');
    $data2 = $this->handler->read('concurrent');

    expect($data1)->toBe('original-data')
        ->and($data2)->toBe('original-data');
});

it('handles overwriting session data', function (): void {
    $this->handler->open($this->sessionPath, 'PHPSESSID');

    $this->handler->write('overwrite', 'first');
    $this->handler->write('overwrite', 'second');

    expect($this->handler->read('overwrite'))->toBe('second');
});

it('handles empty session data', function (): void {
    $this->handler->open($this->sessionPath, 'PHPSESSID');

    $this->handler->write('empty', '');

    expect($this->handler->read('empty'))->toBe('');
});

it('returns true from write', function (): void {
    $this->handler->open($this->sessionPath, 'PHPSESSID');

    expect($this->handler->write('test', 'data'))->toBeTrue();
});

it('throws SessionWriteException when fwrite does not write all bytes', function (): void {
    $this->handler->open($this->sessionPath, 'PHPSESSID');

    // Register a stream wrapper that simulates partial writes
    stream_wrapper_register('partial-write', PartialWriteStream::class);

    try {
        $handler = new FileSessionHandler(
            createSessionConfig('partial-write://session-dir'),
            new FakeClock(),
            new ProjectPaths(sys_get_temp_dir()),
            new SessionIdGenerator(),
        );
        expect(fn () => $handler->write('test-id', 'some-data'))
            ->toThrow(SessionWriteException::class);
    } finally {
        stream_wrapper_unregister('partial-write');
    }
});

it('throws SessionWriteException when ftruncate fails', function (): void {
    $this->handler->open($this->sessionPath, 'PHPSESSID');

    stream_wrapper_register('fail-truncate', FailTruncateStream::class);

    try {
        $handler = new FileSessionHandler(
            createSessionConfig('fail-truncate://session-dir'),
            new FakeClock(),
            new ProjectPaths(sys_get_temp_dir()),
            new SessionIdGenerator(),
        );
        expect(fn () => $handler->write('test-id', 'some-data'))
            ->toThrow(SessionWriteException::class);
    } finally {
        stream_wrapper_unregister('fail-truncate');
    }
});

it('leaves an existing session file at 0600 after a subsequent rewrite', function (): void {
    $this->handler->open($this->sessionPath, 'PHPSESSID');

    // Write once and verify permissions
    $this->handler->write('rewrite-test', 'first-data');
    $file = $this->sessionPath . '/sess_rewrite-test';
    expect(fileperms($file) & 0777)->toBe(0600);

    // Rewrite and verify permissions remain 0600
    $this->handler->write('rewrite-test', 'second-data');

    expect(fileperms($file) & 0777)->toBe(0600);
});

it('still reads back exactly what was written for a normal write', function (): void {
    $this->handler->open($this->sessionPath, 'PHPSESSID');

    $data = 'user|a:1:{s:4:"name";s:5:"Alice";}';
    $this->handler->write('normal-write', $data);

    expect($this->handler->read('normal-write'))->toBe($data);
});

it('creates the session directory with 0700 permissions on open', function (): void {
    $this->handler->open($this->sessionPath, 'PHPSESSID');

    expect(fileperms($this->sessionPath) & 0777)->toBe(0700);
});

it('creates a session file with 0600 permissions after write', function (): void {
    $this->handler->open($this->sessionPath, 'PHPSESSID');
    $this->handler->write('perm-test', 'data');

    $file = $this->sessionPath . '/sess_perm-test';

    expect(fileperms($file) & 0777)->toBe(0600);
});

describe('strict session ids', function (): void {
    it('validates an id whose session file exists within the lifetime', function (): void {
        $this->handler->open($this->sessionPath, 'PHPSESSID');
        $this->handler->write('live-session', 'data');
        touch($this->sessionPath . '/sess_live-session', $this->clock->now()->getTimestamp() - 3600);

        expect($this->handler->validateId('live-session'))->toBeTrue();
    });

    it('rejects an id with no session file', function (): void {
        $this->handler->open($this->sessionPath, 'PHPSESSID');

        expect($this->handler->validateId('never-issued'))->toBeFalse();
    });

    it('rejects an id whose session file is older than the lifetime', function (): void {
        $this->handler->open($this->sessionPath, 'PHPSESSID');
        $this->handler->write('stale-session', 'data');
        touch($this->sessionPath . '/sess_stale-session', $this->clock->now()->getTimestamp() - 3601);

        expect($this->handler->validateId('stale-session'))->toBeFalse();
    });

    it('rejects an id once the clock moves past the lifetime', function (): void {
        $this->handler->open($this->sessionPath, 'PHPSESSID');
        $this->handler->write('aging-session', 'data');
        touch($this->sessionPath . '/sess_aging-session', $this->clock->now()->getTimestamp());

        $before = $this->handler->validateId('aging-session');
        $this->clock->travel('+61 minutes');

        expect($before)->toBeTrue()
            ->and($this->handler->validateId('aging-session'))->toBeFalse();
    });

    it('treats a file session as expired once the lifetime Duration has passed', function (): void {
        $shipped = require dirname(__DIR__, 3) . '/session/config/session.php';
        $handler = new FileSessionHandler(
            new SessionConfig(new FakeConfigRepository([
                'session.path' => $this->sessionPath,
                'session.lifetime' => $shipped['lifetime'],
            ])),
            $this->clock,
            new ProjectPaths(sys_get_temp_dir()),
            new SessionIdGenerator(),
        );
        $handler->open($this->sessionPath, 'PHPSESSID');
        $handler->write('edge-session', 'data');
        $file = $this->sessionPath . '/sess_edge-session';

        touch($file, $this->clock->now()->getTimestamp() - 7200);
        $atLimit = $handler->validateId('edge-session');
        touch($file, $this->clock->now()->getTimestamp() - 7201);

        expect($atLimit)->toBeTrue()
            ->and($handler->validateId('edge-session'))->toBeFalse();
    });

    it('updates the session file timestamp without changing its payload', function (): void {
        $this->handler->open($this->sessionPath, 'PHPSESSID');
        $this->handler->write('touched-session', 'payload');
        $file = $this->sessionPath . '/sess_touched-session';
        touch($file, $this->clock->now()->getTimestamp() - 1800);

        $result = $this->handler->updateTimestamp('touched-session', 'ignored-data');
        clearstatcache(true, $file);

        expect($result)->toBeTrue()
            ->and(filemtime($file))->toBe($this->clock->now()->getTimestamp())
            ->and(file_get_contents($file))->toBe('payload');
    });

    it('returns true when updating the timestamp of an id whose file no longer exists', function (): void {
        $this->handler->open($this->sessionPath, 'PHPSESSID');

        expect($this->handler->updateTimestamp('gone-session', ''))->toBeTrue();
    });

    it('stamps the session file mtime with the clock on write', function (): void {
        $this->handler->open($this->sessionPath, 'PHPSESSID');

        $this->handler->write('stamped-session', 'data');
        $file = $this->sessionPath . '/sess_stamped-session';
        clearstatcache(true, $file);

        expect(filemtime($file))->toBe($this->clock->now()->getTimestamp());
    });

    it('sees a fresh mtime after the file changes within the same process', function (): void {
        $this->handler->open($this->sessionPath, 'PHPSESSID');
        $this->handler->write('restat-session', 'data');
        $file = $this->sessionPath . '/sess_restat-session';
        $before = $this->handler->validateId('restat-session');

        // Age the file behind PHP's stat cache, as another worker process would.
        exec('touch -t 200001010000 ' . escapeshellarg($file));

        expect($before)->toBeTrue()
            ->and($this->handler->validateId('restat-session'))->toBeFalse();
    });

    it('does not create a session file when updating the timestamp of an unknown id', function (): void {
        $this->handler->open($this->sessionPath, 'PHPSESSID');

        $this->handler->updateTimestamp('never-issued', '');

        expect(file_exists($this->sessionPath . '/sess_never-issued'))->toBeFalse();
    });
});

describe('session path resolution', function (): void {
    beforeEach(function (): void {
        $this->projectBase = getSessionTestPath();
        mkdir($this->projectBase . '/public', 0755, true);
        $this->originalCwd = getcwd();
    });

    afterEach(function (): void {
        chdir($this->originalCwd);
        exec('rm -rf ' . escapeshellarg($this->projectBase));
    });

    it('resolves a relative path against the project base instead of the working directory', function (): void {
        // FPM, CGI and mod_php chdir into public/ before running the front controller.
        chdir($this->projectBase . '/public');

        $handler = new FileSessionHandler(
            createSessionConfig('storage/sessions'),
            new FakeClock(),
            new ProjectPaths($this->projectBase),
            new SessionIdGenerator(),
        );
        $handler->open('', 'PHPSESSID');
        $handler->write('resolved-session', 'data');

        expect(is_file($this->projectBase . '/storage/sessions/sess_resolved-session'))->toBeTrue()
            ->and(is_dir($this->projectBase . '/public/storage'))->toBeFalse();
    });

    it('leaves an absolute path untouched', function (): void {
        $absolute = $this->projectBase . '/elsewhere/sessions';

        $handler = new FileSessionHandler(
            createSessionConfig($absolute),
            new FakeClock(),
            new ProjectPaths('/some/other/base'),
            new SessionIdGenerator(),
        );
        $handler->open('', 'PHPSESSID');
        $handler->write('absolute-session', 'data');

        expect(is_file($absolute . '/sess_absolute-session'))->toBeTrue();
    });

    it('refuses a relative path that resolves inside the public directory', function (): void {
        new FileSessionHandler(
            createSessionConfig('public/storage/sessions'),
            new FakeClock(),
            new ProjectPaths($this->projectBase),
            new SessionIdGenerator(),
        );
    })->throws(InsecureSessionPathException::class);

    it('refuses an absolute path inside the public directory', function (): void {
        new FileSessionHandler(
            createSessionConfig($this->projectBase . '/public/sessions'),
            new FakeClock(),
            new ProjectPaths($this->projectBase),
            new SessionIdGenerator(),
        );
    })->throws(InsecureSessionPathException::class);

    it('refuses the public directory itself', function (): void {
        new FileSessionHandler(
            createSessionConfig('public'),
            new FakeClock(),
            new ProjectPaths($this->projectBase),
            new SessionIdGenerator(),
        );
    })->throws(InsecureSessionPathException::class);

    it('refuses a path that reaches the public directory through dot segments', function (): void {
        new FileSessionHandler(
            createSessionConfig('storage/../public/./sessions'),
            new FakeClock(),
            new ProjectPaths($this->projectBase),
            new SessionIdGenerator(),
        );
    })->throws(InsecureSessionPathException::class);

    it('allows a sibling directory whose name merely starts with public', function (): void {
        $handler = new FileSessionHandler(
            createSessionConfig('public-sessions'),
            new FakeClock(),
            new ProjectPaths($this->projectBase),
            new SessionIdGenerator(),
        );
        $handler->open('', 'PHPSESSID');

        expect(is_dir($this->projectBase . '/public-sessions'))->toBeTrue();
    });

    it('explains which path was refused and how to fix it', function (): void {
        try {
            new FileSessionHandler(
                createSessionConfig('public/storage/sessions'),
                new FakeClock(),
                new ProjectPaths($this->projectBase),
                new SessionIdGenerator(),
            );
        } catch (InsecureSessionPathException $e) {
            expect($e->getMessage())->toContain('public')
                ->and($e->getContext())->toContain($this->projectBase . '/public/storage/sessions')
                ->and($e->getSuggestion())->toContain('session.path');

            return;
        }

        throw new RuntimeException('Expected InsecureSessionPathException');
    });
});

describe('stream errors', function (): void {
    beforeEach(function (): void {
        $this->workDir = sys_get_temp_dir() . '/marko-session-stream-' . bin2hex(random_bytes(8));
        mkdir($this->workDir, 0755, true);
        $this->errors = [];
        set_error_handler(function (int $errno, string $errstr): bool {
            $this->errors[] = $errstr;

            return true;
        });
    });

    afterEach(function (): void {
        restore_error_handler();
        exec('chmod -R u+rwx ' . escapeshellarg($this->workDir) . ' && rm -rf ' . escapeshellarg($this->workDir));
    });

    it(
        'throws SessionWriteException with the StreamException as previous when the session directory cannot be created',
        function (): void {
            $blocker = $this->workDir . '/blocker';
            file_put_contents($blocker, 'x');
            $handler = new FileSessionHandler(
                createSessionConfig($blocker . '/sessions'),
                new FakeClock(),
                new ProjectPaths(sys_get_temp_dir()),
                new SessionIdGenerator(),
            );

            try {
                $handler->open($this->workDir, 'PHPSESSID');
            } catch (SessionWriteException $e) {
                expect($e->getPrevious())->toBeInstanceOf(StreamException::class)
                    ->and($e->getMessage())->toContain('Not a directory')
                    ->and($e->getContext())->toContain($blocker . '/sessions')
                    ->and($this->errors)->toBeEmpty();

                return;
            }

            throw new RuntimeException('Expected SessionWriteException');
        },
    );

    it(
        'returns false without raising a PHP error when a session file cannot be opened for reading',
        function (): void {
            $handler = new FileSessionHandler(
                createSessionConfig($this->workDir),
                new FakeClock(),
                new ProjectPaths(sys_get_temp_dir()),
                new SessionIdGenerator(),
            );
            $file = $this->workDir . '/sess_locked';
            file_put_contents($file, 'data');
            chmod($file, 0000);

            try {
                $result = $handler->read('locked');
            } finally {
                chmod($file, 0600);
            }

            expect($result)->toBeFalse()
                ->and($this->errors)->toBeEmpty();
        },
    )->skip(fn () => function_exists('posix_geteuid')
        && posix_geteuid() === 0, 'root can open any file');

    it(
        'returns false without raising a PHP error when a session file cannot be opened for writing',
        function (): void {
            $handler = new FileSessionHandler(
                createSessionConfig($this->workDir),
                new FakeClock(),
                new ProjectPaths(sys_get_temp_dir()),
                new SessionIdGenerator(),
            );
            $file = $this->workDir . '/sess_locked';
            file_put_contents($file, 'data');
            chmod($file, 0000);

            try {
                $result = $handler->write('locked', 'new');
            } finally {
                chmod($file, 0600);
            }

            expect($result)->toBeFalse()
                ->and($this->errors)->toBeEmpty();
        },
    )->skip(fn () => function_exists('posix_geteuid')
        && posix_geteuid() === 0, 'root can open any file');

    it('returns false without raising a PHP error when a session file cannot be destroyed', function (): void {
        $handler = new FileSessionHandler(
            createSessionConfig($this->workDir),
            new FakeClock(),
            new ProjectPaths(sys_get_temp_dir()),
            new SessionIdGenerator(),
        );
        file_put_contents($this->workDir . '/sess_kept', 'data');
        chmod($this->workDir, 0555);

        try {
            $result = $handler->destroy('kept');
        } finally {
            chmod($this->workDir, 0755);
        }

        expect($result)->toBeFalse()
            ->and($this->errors)->toBeEmpty();
    })->skip(fn () => function_exists('posix_geteuid')
        && posix_geteuid() === 0, 'root can delete from any directory');

    it('raises no PHP error when garbage collection cannot remove an expired session file', function (): void {
        $clock = new FakeClock('2026-01-01 12:00:00 UTC');
        $handler = new FileSessionHandler(
            createSessionConfig($this->workDir),
            $clock,
            new ProjectPaths(sys_get_temp_dir()),
            new SessionIdGenerator(),
        );
        $file = $this->workDir . '/sess_old';
        file_put_contents($file, 'data');
        touch($file, $clock->now()->getTimestamp() - 1000);
        chmod($this->workDir, 0555);

        try {
            $result = $handler->gc(60);
        } finally {
            chmod($this->workDir, 0755);
        }

        expect($result)->toBe(0)
            ->and($this->errors)->toBeEmpty();
    })->skip(fn () => function_exists('posix_geteuid')
        && posix_geteuid() === 0, 'root can delete from any directory');
});

it('updates the payload and timestamp of an existing session file', function (): void {
    $this->handler->open($this->sessionPath, 'PHPSESSID');
    $this->handler->write('live-session', 'old');
    $file = $this->sessionPath . '/sess_live-session';
    touch($file, $this->clock->now()->getTimestamp() - 500);
    chmod($file, 0644);

    $result = $this->handler->update('live-session', 'new-payload');
    clearstatcache(true, $file);

    expect($result)->toBeTrue()
        ->and($this->handler->read('live-session'))->toBe('new-payload')
        ->and(filemtime($file))->toBe($this->clock->now()->getTimestamp())
        ->and(fileperms($file) & 0777)->toBe(0600);
});

it('returns false and creates no file when updating a session that does not exist', function (): void {
    $this->handler->open($this->sessionPath, 'PHPSESSID');

    $result = $this->handler->update('gone-session', 'payload');

    expect($result)->toBeFalse()
        ->and(file_exists($this->sessionPath . '/sess_gone-session'))->toBeFalse();
});

it('creates no file when the session is removed while update waits for the lock', function (): void {
    mkdir($this->sessionPath, 0700, true);
    file_put_contents($this->sessionPath . '/sess_racing', 'old');
    RaceSessionStream::reset();
    stream_wrapper_register(RaceSessionStream::SCHEME, RaceSessionStream::class);

    try {
        $handler = createRaceHandler($this->sessionPath, $this->clock);
        $result = $handler->update('racing', 'late-payload');
    } finally {
        stream_wrapper_unregister(RaceSessionStream::SCHEME);
    }

    clearstatcache(true);

    expect($result)->toBeFalse()
        ->and(file_exists($this->sessionPath . '/sess_racing'))->toBeFalse();
});

it('reads a session removed while read waits for the lock as missing without a warning', function (): void {
    mkdir($this->sessionPath, 0700, true);
    file_put_contents($this->sessionPath . '/sess_racing', 'old');
    RaceSessionStream::reset();
    RaceSessionStream::$removeOnFirstSharedLock = true;
    stream_wrapper_register(RaceSessionStream::SCHEME, RaceSessionStream::class);
    $warnings = [];
    set_error_handler(function (int $severity, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });

    try {
        $handler = createRaceHandler($this->sessionPath, $this->clock);
        $result = $handler->read('racing');
    } finally {
        restore_error_handler();
        stream_wrapper_unregister(RaceSessionStream::SCHEME);
    }

    expect($warnings)->toBeEmpty()
        ->and($result)->toBe('');
});

it('creates no file when the session is removed while updateTimestamp waits for the lock', function (): void {
    mkdir($this->sessionPath, 0700, true);
    file_put_contents($this->sessionPath . '/sess_racing', 'old');
    RaceSessionStream::reset();
    stream_wrapper_register(RaceSessionStream::SCHEME, RaceSessionStream::class);

    try {
        $handler = createRaceHandler($this->sessionPath, $this->clock);
        $result = $handler->updateTimestamp('racing', 'ignored');
    } finally {
        stream_wrapper_unregister(RaceSessionStream::SCHEME);
    }

    clearstatcache(true);

    expect($result)->toBeTrue()
        ->and(file_exists($this->sessionPath . '/sess_racing'))->toBeFalse();
});

it('throws SessionWriteException when an existing session file cannot be opened for an update', function (
    string $method,
): void {
    $this->handler->open($this->sessionPath, 'PHPSESSID');
    // A directory under the session file name exists but cannot be opened for writing.
    mkdir($this->sessionPath . '/sess_unopenable');

    try {
        $this->handler->$method('unopenable', 'payload');
        $thrown = null;
    } catch (SessionWriteException $exception) {
        $thrown = $exception;
    } finally {
        rmdir($this->sessionPath . '/sess_unopenable');
    }

    expect($thrown)->toBeInstanceOf(SessionWriteException::class)
        ->and($thrown->getContext())->toContain($this->sessionPath . '/sess_unopenable')
        ->and($thrown->getSuggestion())->not->toBe('');
})->with(['update', 'updateTimestamp']);

it('holds the exclusive lock while it destroys a session file', function (): void {
    mkdir($this->sessionPath, 0700, true);
    file_put_contents($this->sessionPath . '/sess_leaving', 'data');
    RaceSessionStream::reset();
    RaceSessionStream::$removeOnFirstLock = false;
    stream_wrapper_register(RaceSessionStream::SCHEME, RaceSessionStream::class);

    try {
        $handler = createRaceHandler($this->sessionPath, $this->clock);
        $result = $handler->destroy('leaving');
    } finally {
        stream_wrapper_unregister(RaceSessionStream::SCHEME);
    }

    clearstatcache(true);

    expect($result)->toBeTrue()
        ->and(RaceSessionStream::$events)->toBe(['lock', 'unlink', 'unlock'])
        ->and(file_exists($this->sessionPath . '/sess_leaving'))->toBeFalse();
});

it('keeps a session file that was refreshed while garbage collection waited for the lock', function (): void {
    $this->handler->open($this->sessionPath, 'PHPSESSID');
    $this->handler->write('refreshed', 'data');
    $file = $this->sessionPath . '/sess_refreshed';
    $now = $this->clock->now()->getTimestamp();
    touch($file, $now - 3700);

    // A request that holds the lock, then refreshes the session and unlocks.
    $code = '$handle = fopen(' . var_export($file, true) . ', "r+");'
        . 'flock($handle, LOCK_EX);'
        . 'echo "ready\n";'
        . 'usleep(300000);'
        . 'touch(' . var_export($file, true) . ', ' . $now . ');'
        . 'flock($handle, LOCK_UN);';
    $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w']], $pipes);
    $ready = fgets($pipes[1]);

    try {
        $count = $this->handler->gc(3600);
    } finally {
        fclose($pipes[1]);
        proc_close($process);
    }

    clearstatcache(true);

    expect($ready)->toBe("ready\n")
        ->and($count)->toBe(0)
        ->and(file_exists($file))->toBeTrue();
});
