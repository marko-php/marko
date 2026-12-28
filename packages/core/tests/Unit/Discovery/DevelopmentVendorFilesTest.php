<?php

declare(strict_types=1);

use Marko\Core\Discovery\DevelopmentVendorFiles;
use Marko\Core\Discovery\VendorAttributeFiles;
use Marko\Core\Exceptions\DiscoveryCacheException;
use Marko\Core\Path\ProjectPaths;

/**
 * A project with an installed.json, no store, and room for only one byte of any file.
 */
class DevelopmentVendorFullDisk
{
    /** @var ?resource set by PHP */
    public $context;

    private bool $isFull = false;

    /** @noinspection PhpUnused - Called by PHP's stream layer */
    public function url_stat(
        string $path,
    ): array|false {
        if (str_ends_with($path, 'installed.json')) {
            return ['mode' => 0100644, 'mtime' => 1];
        }

        return (str_ends_with($path, '.json') || str_ends_with($path, '.tmp'))
            ? false
            : ['mode' => 0040755];
    }

    /** @noinspection PhpUnused - Called by PHP's stream layer */
    public function stream_open(): bool
    {
        return true;
    }

    /** @noinspection PhpUnused - Called by PHP's stream layer */
    public function stream_read(): string
    {
        return '';
    }

    /** @noinspection PhpUnused - Called by PHP's stream layer */
    public function stream_eof(): bool
    {
        return true;
    }

    /** @noinspection PhpUnused - Called by PHP's stream layer */
    public function stream_write(): int
    {
        if ($this->isFull) {
            return 0;
        }

        $this->isFull = true;

        return 1;
    }

    /** @noinspection PhpUnused - Called by PHP's stream layer */
    public function stream_close(): void {}

    /** @noinspection PhpUnused - Called by PHP's stream layer */
    public function rename(): bool
    {
        return true;
    }
}

/**
 * Remove a temporary project and everything in it.
 */
function developmentVendorRemove(
    string $base,
): void {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($iterator as $entry) {
        if ($entry->isDir()) {
            rmdir($entry->getPathname());
        } else {
            unlink($entry->getPathname());
        }
    }

    rmdir($base);
}

/**
 * Write vendor/composer/installed.json of the temporary project.
 */
function developmentVendorInstalled(
    string $base,
    string $content = '{"packages":[]}',
): string {
    $path = $base . '/vendor/composer/installed.json';

    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0755, true);
    }

    file_put_contents($path, $content);
    clearstatcache(true, $path);

    return $path;
}

/**
 * Two lists whose files are not in alphabetical order.
 *
 * @return array<string, list<string>>
 */
function developmentVendorLists(
    string $base,
): array {
    $blog = $base . '/vendor/acme/blog/src';
    $shop = $base . '/vendor/acme/shop/src';

    return [
        $shop => ["$shop/Zeta.php", "$shop/Alpha.php"],
        $blog => ["$blog/Post.php", "$blog/Comment.php"],
    ];
}

/**
 * A boot: load the store, record the lists, save.
 *
 * @param array<string, list<string>> $lists
 */
function developmentVendorBoot(
    string $base,
    array $lists,
): DevelopmentVendorFiles {
    $store = new DevelopmentVendorFiles(new ProjectPaths($base));
    $store->load();

    foreach ($lists as $directory => $files) {
        VendorAttributeFiles::record($directory, $files);
    }

    $store->save();

    return $store;
}

/**
 * What a following boot restores from the store.
 *
 * @return array<string, list<string>>
 */
function developmentVendorRestored(
    string $base,
): array {
    VendorAttributeFiles::clear();
    new DevelopmentVendorFiles(new ProjectPaths($base))->load();

    return VendorAttributeFiles::all();
}

/**
 * Run the callback with error_log() pointed at a file and return the lines it wrote.
 *
 * @return list<string>
 */
function developmentVendorReports(
    string $base,
    Closure $callback,
): array {
    $errorLog = $base . '/error.log';
    $previous = ini_set('error_log', $errorLog);

    try {
        $callback();
    } finally {
        ini_set('error_log', (string) $previous);
    }

    if (!is_file($errorLog)) {
        return [];
    }

    $lines = file($errorLog, FILE_IGNORE_NEW_LINES);
    unlink($errorLog);

    return $lines;
}

beforeEach(function (): void {
    VendorAttributeFiles::clear();
    $this->base = sys_get_temp_dir() . '/marko_devvendor_' . bin2hex(random_bytes(8));
    mkdir($this->base, 0755, true);
    $this->store = new DevelopmentVendorFiles(new ProjectPaths($this->base));
});

afterEach(function (): void {
    VendorAttributeFiles::clear();
    developmentVendorRemove($this->base);
});

it('restores the saved lists in their order when installed.json is unchanged', function (): void {
    $installed = developmentVendorInstalled($this->base);
    $lists = developmentVendorLists($this->base);
    developmentVendorBoot($this->base, $lists);
    $stored = json_decode(file_get_contents($this->store->path()), true, flags: JSON_THROW_ON_ERROR);

    $restored = developmentVendorRestored($this->base);
    ksort($lists);

    expect($restored)->toBe($lists)
        ->and(VendorAttributeFiles::isEnabled())->toBeTrue()
        ->and($this->store->path())->toBe($this->base . '/storage/cache/discovery-development-vendor.json')
        ->and($stored)->toBe([
            'version' => 2,
            'installed' => ['hash' => hash_file('xxh128', $installed), 'modifiedTime' => filemtime($installed)],
            'directories' => [
                'vendor/acme/blog/src' => ['vendor/acme/blog/src/Post.php', 'vendor/acme/blog/src/Comment.php'],
                'vendor/acme/shop/src' => ['vendor/acme/shop/src/Zeta.php', 'vendor/acme/shop/src/Alpha.php'],
            ],
        ]);
});

it('stores vendor directories and files relative to the project root', function (): void {
    developmentVendorInstalled($this->base);
    developmentVendorBoot($this->base, developmentVendorLists($this->base));

    $stored = json_decode(file_get_contents($this->store->path()), true, flags: JSON_THROW_ON_ERROR);

    expect($stored['directories'])->toBe([
        'vendor/acme/blog/src' => ['vendor/acme/blog/src/Post.php', 'vendor/acme/blog/src/Comment.php'],
        'vendor/acme/shop/src' => ['vendor/acme/shop/src/Zeta.php', 'vendor/acme/shop/src/Alpha.php'],
    ]);
});

it('restores vendor lists stored under another project root with paths of the current root', function (): void {
    $installed = developmentVendorInstalled($this->base);
    developmentVendorBoot($this->base, developmentVendorLists($this->base));
    // The same project at another path, as a container and its host see one checkout
    $moved = $this->base . '_moved';
    $copy = developmentVendorInstalled($moved, file_get_contents($installed));

    try {
        touch($copy, filemtime($installed));
        $store = new DevelopmentVendorFiles(new ProjectPaths($moved));
        mkdir(dirname($store->path()), 0755, true);
        copy($this->store->path(), $store->path());
        $writtenAt = time() - 3600;
        touch($store->path(), $writtenAt);
        VendorAttributeFiles::clear();
        clearstatcache();

        $store->load();
        $restored = VendorAttributeFiles::all();
        $store->save();
        clearstatcache(true, $store->path());
        $expected = developmentVendorLists($moved);
        ksort($expected);

        expect($restored)->toBe($expected)
            ->and(filemtime($store->path()))->toBe($writtenAt);
    } finally {
        developmentVendorRemove($moved);
    }
});

it('restores lists whose file paths use a backslash separator', function (): void {
    developmentVendorInstalled($this->base);
    // As on Windows: the directory is put together with "/", the walk appends files with "\"
    $lists = [
        'C:\\app/vendor/acme/blog/src' => [
            'C:\\app/vendor/acme/blog/src\\Post.php',
            'C:\\app/vendor/acme/blog/src\\Models\\Comment.php',
        ],
    ];
    developmentVendorBoot($this->base, $lists);

    $reports = developmentVendorReports($this->base, fn () => $this->store->load());

    expect(VendorAttributeFiles::all())->toBe($lists)
        ->and($reports)->toBeEmpty();
});

it('restores nothing and reports nothing when relative files use the separator of Windows', function (): void {
    $installed = developmentVendorInstalled($this->base);
    mkdir(dirname($this->store->path()), 0755, true);
    // Written on Windows for the same installed.json: here none of these files would be found
    file_put_contents($this->store->path(), json_encode([
        'version' => 2,
        'installed' => ['hash' => hash_file('xxh128', $installed), 'modifiedTime' => filemtime($installed)],
        'directories' => [
            'vendor/acme/shop/src' => ['vendor/acme/shop/src/Zeta.php'],
            'vendor/acme/blog/src' => ['vendor/acme/blog/src\\Post.php'],
        ],
    ], JSON_THROW_ON_ERROR));

    $reports = developmentVendorReports($this->base, fn () => $this->store->load());
    $restored = VendorAttributeFiles::all();
    $this->store->save();
    $stored = json_decode(file_get_contents($this->store->path()), true, flags: JSON_THROW_ON_ERROR);

    expect($restored)->toBeEmpty()
        ->and($reports)->toBeEmpty()
        ->and($stored['directories'])->toBeEmpty();
})->skipOnWindows();

it('restores nothing when installed.json changed', function (Closure $change): void {
    $installed = developmentVendorInstalled($this->base);
    $lists = developmentVendorLists($this->base);
    developmentVendorBoot($this->base, $lists);
    $change($installed, filemtime($installed));
    clearstatcache(true, $installed);

    // The lists of the boot above are still recorded: load() has to drop them
    $this->store->load();

    expect(VendorAttributeFiles::all())->toBeEmpty()
        ->and(VendorAttributeFiles::isEnabled())->toBeTrue();
})->with([
    'content' => [function (string $installed, int $modifiedTime): void {
        file_put_contents($installed, '{"packages":[1]}');
        touch($installed, $modifiedTime);
    }],
    'modified time only' => [function (string $installed, int $modifiedTime): void {
        touch($installed, $modifiedTime + 100);
    }],
]);

it('restores nothing and reports nothing without a usable store', function (?string $store): void {
    $installed = developmentVendorInstalled($this->base);

    if ($store !== null) {
        // The key matches, so only the version keeps the lists from being restored
        $key = json_encode(['hash' => hash_file('xxh128', $installed), 'modifiedTime' => filemtime($installed)]);
        mkdir(dirname($this->store->path()), 0755, true);
        file_put_contents($this->store->path(), sprintf($store, $key));
    }

    $reports = developmentVendorReports($this->base, fn () => $this->store->load());

    expect(VendorAttributeFiles::all())->toBeEmpty()
        ->and(VendorAttributeFiles::isEnabled())->toBeTrue()
        ->and($reports)->toBeEmpty();
})->with([
    'no file' => [null],
    'another version' => ['{"version":1,"installed":%s,"directories":{"/a":["/a/A.php"],"/bad":1}}'],
]);

it('leaves the record disabled and writes nothing when installed.json does not exist', function (): void {
    $content = '{"version":2,"installed":{},"directories":{}}';
    mkdir(dirname($this->store->path()), 0755, true);
    file_put_contents($this->store->path(), $content);
    // Left over from an earlier boot: load() has to drop both
    VendorAttributeFiles::enable($this->base . '/vendor');
    VendorAttributeFiles::record($this->base . '/vendor/acme/blog/src', []);

    $this->store->load();
    $enabled = VendorAttributeFiles::isEnabled();
    $restored = VendorAttributeFiles::all();
    VendorAttributeFiles::record($this->base . '/vendor/acme/blog/src', []);
    $this->store->save();

    expect($enabled)->toBeFalse()
        ->and($restored)->toBeEmpty()
        ->and(file_get_contents($this->store->path()))->toBe($content);
});

it('writes nothing when nothing changed since load', function (): void {
    developmentVendorInstalled($this->base);

    // Nothing recorded and no store file
    developmentVendorBoot($this->base, []);
    $createdWithoutLists = file_exists($this->store->path());

    $lists = developmentVendorLists($this->base);
    developmentVendorBoot($this->base, $lists);
    $writtenAt = time() - 3600;
    touch($this->store->path(), $writtenAt);
    // Recorded again in the opposite directory order: order of directories is not a difference
    developmentVendorBoot($this->base, array_reverse($lists, true));
    clearstatcache(true, $this->store->path());

    expect($createdWithoutLists)->toBeFalse()
        ->and(filemtime($this->store->path()))->toBe($writtenAt);
});

it('reports a corrupt store and restores nothing', function (string $content, string $reason): void {
    $installed = developmentVendorInstalled($this->base);
    $key = json_encode(['hash' => hash_file('xxh128', $installed), 'modifiedTime' => filemtime($installed)]);
    mkdir(dirname($this->store->path()), 0755, true);
    // The key matches and the first directory is fine on its own: one bad entry drops it too
    file_put_contents($this->store->path(), str_replace(
        ['%key', '%good'],
        [$key, '"/good":["/good/Good.php"]'],
        $content,
    ));

    $reports = developmentVendorReports($this->base, fn () => $this->store->load());

    expect(VendorAttributeFiles::all())->toBeEmpty()
        ->and($reports)->toHaveCount(1)
        ->and($reports[0])->toContain($this->store->path())
        ->toContain($reason);
})->with(function (): array {
    $entry = fn (string $json): array => [
        '{"version":2,"installed":%key,"directories":{%good,' . $json . '}}',
        "the entry '/bad'",
    ];

    return [
        'invalid JSON' => ['{"version":2,', 'Syntax error'],
        'not an object' => ['"a string"', 'not an object'],
        'no version' => ['{"installed":%key,"directories":{%good}}', "'version'"],
        'directories not an object' => ['{"version":2,"installed":%key,"directories":"none"}', "'directories'"],
        'a directory that is not a string' => [
            '{"version":2,"installed":%key,"directories":{%good,"7":[]}}',
            "the entry '7'",
        ],
        'an entry with a wrong type' => $entry('"/bad":"/bad/A.php"'),
        'files that are not a list' => $entry('"/bad":{"a":"/bad/A.php"}'),
        'a file that is not a string' => $entry('"/bad":[1]'),
        'a file outside its directory' => $entry('"/bad":["/badder/A.php"]'),
        'a path with a .. segment' => $entry('"/bad":["/bad/../etc/A.php"]'),
        'a path with a .. segment between backslashes' => $entry('"/bad":["/bad\\\\..\\\\etc\\\\A.php"]'),
        'a file that is not .php' => $entry('"/bad":["/bad/A.txt"]'),
        'a relative directory with a .. segment' => [
            '{"version":2,"installed":%key,"directories":{%good,"vendor/../etc":["vendor/../etc/A.php"]}}',
            "the entry 'vendor/../etc'",
        ],
        'a relative file with a .. segment' => [
            '{"version":2,"installed":%key,"directories":{%good,"vendor/bad":["vendor/bad/../../A.php"]}}',
            "the entry 'vendor/bad'",
        ],
        // Passes the prefix rule, although the directory is relative and the file is not
        'an absolute file in a relative directory' => [
            '{"version":2,"installed":%key,"directories":{%good,"":["/etc/A.php"]}}',
            "the entry ''",
        ],
    ];
});

it('reports an unwritable store without throwing', function (): void {
    developmentVendorInstalled($this->base);
    $directory = dirname($this->store->path());
    $lists = developmentVendorLists($this->base);

    // A directory in the place of the store lets the temp file be written and makes the rename fail
    mkdir($this->store->path(), 0755, true);
    $renameReports = developmentVendorReports($this->base, function () use ($lists): void {
        developmentVendorBoot($this->base, $lists);
    });
    $left = scandir($directory);

    // A file where the storage directory belongs cannot be written through, whoever runs the test
    rmdir($this->store->path());
    rmdir($directory);
    rmdir(dirname($directory));
    file_put_contents($this->base . '/storage', '');
    $directoryReports = developmentVendorReports(
        $this->base,
        fn () => developmentVendorBoot($this->base, $lists),
    );

    expect($left)->toBe(['.', '..', 'discovery-development-vendor.json'])
        ->and(array_last($renameReports))->toContain($this->store->path())
        ->toContain('could not be written')
        ->and($directoryReports)->toHaveCount(1)
        ->and($directoryReports[0])->toContain($this->store->path())
        ->toContain('Not a directory');
});

it('reports an unreadable store and restores nothing', function (): void {
    developmentVendorInstalled($this->base);
    // A directory in the place of the file cannot be read, whoever runs the test
    mkdir($this->store->path(), 0755, true);

    $reports = developmentVendorReports($this->base, fn () => $this->store->load());

    expect(VendorAttributeFiles::all())->toBeEmpty()
        ->and($reports)->toHaveCount(1)
        ->and($reports[0])->toContain($this->store->path())
        ->toContain('Is a directory');
});

it('saves the store when another process creates the directory first', function (): void {
    developmentVendorInstalled($this->base);
    $store = new class (new ProjectPaths($this->base)) extends DevelopmentVendorFiles
    {
        public bool $raced = false;

        protected function createDirectory(
            string $directory,
        ): void {
            // The other process, between the is_dir() check and our own mkdir()
            mkdir($directory, 0755, true);
            $this->raced = true;
            parent::createDirectory($directory);
        }
    };

    $reports = developmentVendorReports($this->base, function () use ($store): void {
        $store->load();
        VendorAttributeFiles::record($this->base . '/vendor/acme/blog/src', []);
        $store->save();
    });

    expect($store->raced)->toBeTrue()
        ->and($reports)->toBeEmpty()
        ->and(is_file($store->path()))->toBeTrue();
});

it('saves the key installed.json had at load', function (): void {
    $installed = developmentVendorInstalled($this->base);
    $this->store->load();
    VendorAttributeFiles::record($this->base . '/vendor/acme/blog/src', []);
    // Composer runs during the boot: the next boot has to see the difference
    touch($installed, filemtime($installed) + 100);
    clearstatcache(true, $installed);

    $this->store->save();

    expect(developmentVendorRestored($this->base))->toBeEmpty();
});

it('rewrites the store when only the key changed', function (): void {
    $installed = developmentVendorInstalled($this->base);
    $lists = developmentVendorLists($this->base);
    developmentVendorBoot($this->base, $lists);
    touch($installed, filemtime($installed) + 100);
    clearstatcache(true, $installed);

    // The rebuilt lists are the same as the stored ones
    developmentVendorBoot($this->base, $lists);

    ksort($lists);

    expect(developmentVendorRestored($this->base))->toBe($lists);
});

it('reports a path it cannot encode without throwing', function (): void {
    developmentVendorInstalled($this->base);

    $reports = developmentVendorReports($this->base, fn () => developmentVendorBoot($this->base, [
        $this->base . '/vendor/acme' => [$this->base . "/vendor/acme/not-utf-8-\xB1.php"],
    ]));

    expect($reports)->toHaveCount(1)
        ->and($reports[0])->toContain($this->store->path())
        ->toContain('UTF-8');
});

it('reports a full disk without throwing', function (): void {
    stream_wrapper_register('marko-vendor-full-disk', DevelopmentVendorFullDisk::class);

    try {
        $base = 'marko-vendor-full-disk://project';
        $store = new DevelopmentVendorFiles(new ProjectPaths($base));
        $reports = developmentVendorReports($this->base, function () use ($store, $base): void {
            $store->load();
            VendorAttributeFiles::record($base . '/vendor/acme/blog/src', []);
            $store->save();
        });
    } finally {
        stream_wrapper_unregister('marko-vendor-full-disk');
    }

    expect($reports)->toHaveCount(1)
        ->and($reports[0])->toContain($store->path())
        ->toContain('possibly out of free disk space');
});

it('throws when the store cannot be removed on clear', function (): void {
    // A directory in the place of the file cannot be unlinked, whoever runs the test
    mkdir($this->store->path(), 0755, true);

    expect(fn () => $this->store->clear())
        ->toThrow(DiscoveryCacheException::class, "'{$this->store->path()}' could not be written");
});
