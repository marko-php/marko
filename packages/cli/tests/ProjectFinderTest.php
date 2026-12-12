<?php

declare(strict_types=1);

use Marko\Cli\Exceptions\UntrustedProjectException;
use Marko\Cli\ProjectFinder;

const FINDER_CURRENT_UID = 1000;
const FINDER_FOREIGN_UID = 2000;

class OwnershipSeamProjectFinder extends ProjectFinder
{
    /**
     * @param array<string, int> $owners owner uid by absolute path; any other path belongs to the current user
     * @param array<int, string> $loaded
     */
    public function __construct(
        public readonly array $owners = [],
        public readonly ?int $uid = FINDER_CURRENT_UID,
        public readonly string|false $safe = false,
        public readonly array $loaded = [],
    ) {}

    protected function currentUid(): ?int
    {
        return $this->uid;
    }

    protected function ownerOf(
        string $path,
    ): int|false {
        return $this->owners[$path] ?? FINDER_CURRENT_UID;
    }

    protected function safeDirectories(): string|false
    {
        return $this->safe;
    }

    protected function loadedFiles(): array
    {
        return $this->loaded;
    }
}

function removeDirectory(
    string $dir,
): void {
    if (!is_dir($dir)) {
        return;
    }

    $items = scandir($dir);
    foreach ($items as $item) {
        if (
            $item === '.'
            || $item === '..'
        ) {
            continue;
        }

        $path = $dir . '/' . $item;
        if (is_link($path)) {
            unlink($path);
        } elseif (is_dir($path)) {
            removeDirectory($path);
        } else {
            unlink($path);
        }
    }
    rmdir($dir);
}

function createTempDir(): string
{
    return sys_get_temp_dir() . '/marko-test-' . bin2hex(random_bytes(8));
}

it('finds project root when in project directory', function () {
    $tempDir = createTempDir();
    mkdir($tempDir . '/vendor/marko/core', 0755, true);

    try {
        $finder = new ProjectFinder();
        $result = $finder->find($tempDir);

        expect($result)->toBe(realpath($tempDir));
    } finally {
        removeDirectory($tempDir);
    }
});

it('finds project root when in subdirectory of project', function () {
    $tempDir = createTempDir();
    mkdir($tempDir . '/vendor/marko/core', 0755, true);
    mkdir($tempDir . '/src/deep/nested', 0755, true);

    try {
        $finder = new ProjectFinder();
        $result = $finder->find($tempDir . '/src/deep/nested');

        expect($result)->toBe(realpath($tempDir));
    } finally {
        removeDirectory($tempDir);
    }
});

it('returns null when not in a Marko project', function () {
    $tempDir = createTempDir();
    // Create a directory without vendor/marko/core
    mkdir($tempDir . '/some/random/dir', 0755, true);

    try {
        $finder = new ProjectFinder();
        $result = $finder->find($tempDir . '/some/random/dir');

        expect($result)->toBeNull();
    } finally {
        removeDirectory($tempDir);
    }
});

it('stops at filesystem root without infinite loop', function () {
    // Start from filesystem root - should not infinite loop
    $finder = new ProjectFinder();
    $result = $finder->find('/');

    expect($result)->toBeNull();
});

it('returns absolute path to project root', function () {
    $tempDir = createTempDir();
    mkdir($tempDir . '/vendor/marko/core', 0755, true);
    mkdir($tempDir . '/src', 0755, true);

    try {
        $finder = new ProjectFinder();
        // Use relative-style path with .. components
        $result = $finder->find($tempDir . '/src/../src');

        // Result should be an absolute path (starts with /)
        expect($result)->toStartWith('/')
            ->and($result)->not->toContain('..')
            ->and($result)->toBe(realpath($tempDir));
    } finally {
        removeDirectory($tempDir);
    }
});

it('detects project by presence of vendor/marko/core', function () {
    $tempDir = createTempDir();
    // Create vendor directory but NOT vendor/marko/core
    mkdir($tempDir . '/vendor/other/package', 0755, true);

    try {
        $finder = new ProjectFinder();
        $result = $finder->find($tempDir);

        // Should return null - vendor exists but not vendor/marko/core
        expect($result)->toBeNull();
    } finally {
        removeDirectory($tempDir);
    }
});

it('handles symlinked directories correctly', function () {
    $tempDir = createTempDir();
    // Create the real project directory
    mkdir($tempDir . '/real-project/vendor/marko/core', 0755, true);
    mkdir($tempDir . '/real-project/src', 0755, true);

    // Create a symlink to the project
    mkdir($tempDir . '/links', 0755, true);
    symlink($tempDir . '/real-project', $tempDir . '/links/project');

    try {
        $finder = new ProjectFinder();
        $result = $finder->find($tempDir . '/links/project/src');

        // Should resolve to the real path
        expect($result)->toBe(realpath($tempDir . '/real-project'));
    } finally {
        removeDirectory($tempDir);
    }
});

it('refuses a project root owned by another user', function () {
    $tempDir = createTempDir();
    mkdir($tempDir . '/vendor/marko/core', 0755, true);
    $root = realpath($tempDir);

    try {
        $finder = new OwnershipSeamProjectFinder(owners: [$root => FINDER_FOREIGN_UID]);

        expect(fn () => $finder->find($tempDir))->toThrow(UntrustedProjectException::class);
    } finally {
        removeDirectory($tempDir);
    }
});

it('refuses a root-owned project whose vendor directory is owned by another user', function () {
    $tempDir = createTempDir();
    mkdir($tempDir . '/vendor/marko/core', 0755, true);
    $root = realpath($tempDir);

    try {
        $finder = new OwnershipSeamProjectFinder(owners: [
            $root => 0,
            $root . '/vendor' => FINDER_FOREIGN_UID,
        ]);

        expect(fn () => $finder->find($tempDir))->toThrow(UntrustedProjectException::class);
    } finally {
        removeDirectory($tempDir);
    }
});

it('accepts a project whose root and vendor are owned by the current user or root', function () {
    $tempDir = createTempDir();
    mkdir($tempDir . '/vendor/marko/core', 0755, true);
    $root = realpath($tempDir);

    try {
        $finder = new OwnershipSeamProjectFinder(owners: [
            $root => 0,
            $root . '/vendor' => FINDER_CURRENT_UID,
        ]);

        expect($finder->find($tempDir))->toBe($root);
    } finally {
        removeDirectory($tempDir);
    }
});

it('refuses a project whose vendor autoloader is owned by another user', function () {
    $tempDir = createTempDir();
    mkdir($tempDir . '/vendor/marko/core', 0755, true);
    file_put_contents($tempDir . '/vendor/autoload.php', '<?php');
    $root = realpath($tempDir);

    try {
        $finder = new OwnershipSeamProjectFinder(owners: [$root . '/vendor/autoload.php' => FINDER_FOREIGN_UID]);

        expect(fn () => $finder->find($tempDir))->toThrow(UntrustedProjectException::class);
    } finally {
        removeDirectory($tempDir);
    }
});

it('refuses a project whose vendor composer directory is owned by another user', function () {
    $tempDir = createTempDir();
    mkdir($tempDir . '/vendor/marko/core', 0755, true);
    mkdir($tempDir . '/vendor/composer', 0755, true);
    $root = realpath($tempDir);

    try {
        $finder = new OwnershipSeamProjectFinder(owners: [$root . '/vendor/composer' => FINDER_FOREIGN_UID]);

        expect(fn () => $finder->find($tempDir))->toThrow(UntrustedProjectException::class);
    } finally {
        removeDirectory($tempDir);
    }
});

it('refuses a world-writable vendor directory', function () {
    $tempDir = createTempDir();
    mkdir($tempDir . '/vendor/marko/core', 0755, true);
    chmod($tempDir . '/vendor', 0777);

    try {
        $finder = new OwnershipSeamProjectFinder();

        expect(fn () => $finder->find($tempDir))->toThrow(UntrustedProjectException::class);
    } finally {
        removeDirectory($tempDir);
    }
});

it('refuses a world-writable project root even when everything is owned by root or the current user', function () {
    $tempDir = createTempDir();
    mkdir($tempDir . '/vendor/marko/core', 0755, true);
    chmod($tempDir, 01777);
    $root = realpath($tempDir);

    try {
        $finder = new OwnershipSeamProjectFinder(owners: [$root => 0]);

        expect(fn () => $finder->find($tempDir))->toThrow(UntrustedProjectException::class);
    } finally {
        removeDirectory($tempDir);
    }
});

it('refuses a world-writable vendor autoloader', function () {
    $tempDir = createTempDir();
    mkdir($tempDir . '/vendor/marko/core', 0755, true);
    file_put_contents($tempDir . '/vendor/autoload.php', '<?php');
    chmod($tempDir . '/vendor/autoload.php', 0666);

    try {
        $finder = new OwnershipSeamProjectFinder();

        expect(fn () => $finder->find($tempDir))->toThrow(UntrustedProjectException::class);
    } finally {
        removeDirectory($tempDir);
    }
});

it('skips the ownership check when the project\'s autoloader is already loaded', function () {
    $tempDir = createTempDir();
    mkdir($tempDir . '/vendor/marko/core', 0755, true);
    file_put_contents($tempDir . '/vendor/autoload.php', '<?php');
    $root = realpath($tempDir);

    try {
        $finder = new OwnershipSeamProjectFinder(
            owners: [$root => FINDER_FOREIGN_UID],
            loaded: [$root . '/vendor/autoload.php'],
        );

        expect($finder->find($tempDir))->toBe($root);
    } finally {
        removeDirectory($tempDir);
    }
});

it('does not exempt a project whose vendor directory is a symlink to an already-loaded autoloader', function () {
    $tempDir = createTempDir();
    mkdir($tempDir . '/victim/vendor/marko/core', 0755, true);
    file_put_contents($tempDir . '/victim/vendor/autoload.php', '<?php');
    mkdir($tempDir . '/planted/vendor', 0755, true);
    symlink($tempDir . '/victim/vendor', $tempDir . '/planted/vendor-link');
    rmdir($tempDir . '/planted/vendor');
    rename($tempDir . '/planted/vendor-link', $tempDir . '/planted/vendor');
    $victim = realpath($tempDir . '/victim');
    $planted = realpath($tempDir . '/planted');

    try {
        $finder = new OwnershipSeamProjectFinder(
            owners: [$planted => FINDER_FOREIGN_UID],
            loaded: [$victim . '/vendor/autoload.php'],
        );

        expect(fn () => $finder->find($planted))->toThrow(UntrustedProjectException::class);
    } finally {
        removeDirectory($tempDir);
    }
});

it('accepts a foreign-owned project listed in MARKO_SAFE_DIRECTORIES', function () {
    $tempDir = createTempDir();
    mkdir($tempDir . '/vendor/marko/core', 0755, true);
    $root = realpath($tempDir);

    try {
        $finder = new OwnershipSeamProjectFinder(
            owners: [$root => FINDER_FOREIGN_UID],
            safe: '/somewhere/else' . PATH_SEPARATOR . $tempDir,
        );

        expect($finder->find($tempDir))->toBe($root);
    } finally {
        removeDirectory($tempDir);
    }
});

it('accepts a foreign-owned project when MARKO_SAFE_DIRECTORIES is a wildcard', function () {
    $tempDir = createTempDir();
    mkdir($tempDir . '/vendor/marko/core', 0755, true);
    $root = realpath($tempDir);

    try {
        $finder = new OwnershipSeamProjectFinder(
            owners: [$root => FINDER_FOREIGN_UID],
            safe: '*',
        );

        expect($finder->find($tempDir))->toBe($root);
    } finally {
        removeDirectory($tempDir);
    }
});

it('refuses a foreign-owned project that is not listed in MARKO_SAFE_DIRECTORIES', function () {
    $tempDir = createTempDir();
    mkdir($tempDir . '/vendor/marko/core', 0755, true);
    $root = realpath($tempDir);

    try {
        $finder = new OwnershipSeamProjectFinder(
            owners: [$root => FINDER_FOREIGN_UID],
            safe: '/somewhere/else',
        );

        expect(fn () => $finder->find($tempDir))->toThrow(UntrustedProjectException::class);
    } finally {
        removeDirectory($tempDir);
    }
});

it('skips the ownership check when ownership cannot be determined', function () {
    $tempDir = createTempDir();
    mkdir($tempDir . '/vendor/marko/core', 0755, true);
    $root = realpath($tempDir);

    try {
        $finder = new OwnershipSeamProjectFinder(
            owners: [$root => FINDER_FOREIGN_UID],
            uid: null,
        );

        expect($finder->find($tempDir))->toBe($root);
    } finally {
        removeDirectory($tempDir);
    }
});

it('names the directory, its owner and MARKO_SAFE_DIRECTORIES in the refusal', function () {
    $tempDir = createTempDir();
    mkdir($tempDir . '/vendor/marko/core', 0755, true);
    $root = realpath($tempDir);

    try {
        $finder = new OwnershipSeamProjectFinder(owners: [$root . '/vendor' => FINDER_FOREIGN_UID]);

        $exception = null;

        try {
            $finder->find($tempDir);
        } catch (UntrustedProjectException $caught) {
            $exception = $caught;
        }

        expect($exception)->toBeInstanceOf(UntrustedProjectException::class)
            ->and($exception->getMessage())->toContain($root . '/vendor')
            ->and($exception->getMessage())->toContain((string) FINDER_FOREIGN_UID)
            ->and($exception->getContext())->toContain((string) FINDER_CURRENT_UID)
            ->and($exception->getSuggestion())->toContain('MARKO_SAFE_DIRECTORIES')
            ->and($exception->getSuggestion())->toContain('vendor/bin/marko');
    } finally {
        removeDirectory($tempDir);
    }
});

it('finds the project when the posix functions are not available', function () {
    $tempDir = createTempDir();
    $repository = dirname(__DIR__, 3);
    mkdir($tempDir . '/vendor/marko', 0755, true);
    symlink($repository . '/packages/core', $tempDir . '/vendor/marko/core');
    file_put_contents(
        $tempDir . '/vendor/autoload.php',
        '<?php return require ' . var_export($repository . '/vendor/autoload.php', true) . ';',
    );
    $environment = array_filter(
        getenv(),
        fn (string $name): bool => !in_array($name, ['PARATEST', 'TEST_TOKEN', 'UNIQUE_TEST_TOKEN'], true)
            && !str_starts_with($name, 'PEST_PARALLEL'),
        ARRAY_FILTER_USE_KEY,
    );

    try {
        $process = proc_open(
            [
                PHP_BINARY,
                '-d',
                'disable_functions=posix_geteuid',
                $repository . '/packages/cli/bin/marko',
                'list',
            ],
            [
                0 => ['file', '/dev/null', 'r'],
                1 => ['file', $tempDir . '/stdout.txt', 'w'],
                2 => ['file', $tempDir . '/stderr.txt', 'w'],
            ],
            $pipes,
            $tempDir,
            $environment,
        );
        $exitCode = proc_close($process);
        $stdout = file_get_contents($tempDir . '/stdout.txt');
        $stderr = file_get_contents($tempDir . '/stderr.txt');
        $output = $stdout . $stderr;

        expect($stderr)->toBe('', $output)
            ->and($exitCode)->toBe(0, $output)
            ->and(str_contains($stdout, 'module:list'))->toBeTrue($output);
    } finally {
        removeDirectory($tempDir);
    }
});

it('still refuses a project owned by another user when posix is available', function () {
    $tempDir = createTempDir();
    mkdir($tempDir . '/vendor/marko/core', 0755, true);

    try {
        $finder = new class () extends ProjectFinder
        {
            protected function ownerOf(
                string $path,
            ): int|false {
                return posix_geteuid() + 1;
            }

            protected function safeDirectories(): string|false
            {
                return false;
            }

            protected function loadedFiles(): array
            {
                return [];
            }
        };

        expect(fn () => $finder->find($tempDir))->toThrow(UntrustedProjectException::class);
    } finally {
        removeDirectory($tempDir);
    }
})->skip(!function_exists('posix_geteuid'), 'posix is not available');
