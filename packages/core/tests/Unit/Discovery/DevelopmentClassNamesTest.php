<?php

declare(strict_types=1);

use Marko\Core\Discovery\ClassFileParser;
use Marko\Core\Discovery\DevelopmentClassNames;
use Marko\Core\Discovery\ParsedFile;
use Marko\Core\Discovery\ParsedFiles;
use Marko\Core\Exceptions\DiscoveryCacheException;
use Marko\Core\Path\ProjectPaths;

/**
 * A filesystem with its directories in place and room for only one byte of any file.
 */
class DevelopmentStoreFullDisk
{
    /** @var ?resource set by PHP */
    public $context;

    private bool $isFull = false;

    /** @noinspection PhpUnused - Called by PHP's stream layer */
    public function url_stat(): array
    {
        return ['mode' => 0040755];
    }

    /** @noinspection PhpUnused - Called by PHP's stream layer */
    public function stream_open(): bool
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

    /** @noinspection PhpUnused - Called by PHP's stream layer */
    public function unlink(): bool
    {
        return true;
    }
}

/**
 * A filesystem whose writes fail with a stream error and no PHP warning.
 */
class DevelopmentStoreFailedWrite extends DevelopmentStoreFullDisk
{
    /** @noinspection PhpUnused - Called by PHP's stream layer */
    public function stream_write(
        string $data = '',
    ): int {
        // PHP records a stream error for this, and file_put_contents() returns false
        return strlen($data) + 1;
    }
}

/**
 * Remove a temporary project and everything in it.
 */
function developmentStoreRemove(
    string $path,
): void {
    if (!is_dir($path)) {
        unlink($path);

        return;
    }

    foreach (array_diff(scandir($path), ['.', '..']) as $entry) {
        developmentStoreRemove($path . '/' . $entry);
    }

    rmdir($path);
}

/**
 * Write a source file into the temporary project.
 */
function developmentStoreSource(
    string $base,
    string $name,
): string {
    $path = $base . '/' . $name;
    file_put_contents($path, '<?php class Source {}');

    return $path;
}

/**
 * A path below the project root as the store file keeps it.
 */
function developmentStoreKey(
    string $base,
    string $path,
): string {
    return str_starts_with($path, "$base/")
        ? substr($path, strlen("$base/"))
        : $path;
}

/**
 * Write the store file the way a previous boot would have.
 *
 * @param array<string, mixed> $files keyed by the path of the file as it is in the project
 */
function developmentStoreWrite(
    string $base,
    array $files,
    int $version = 2,
): string {
    $store = $base . '/storage/cache/discovery-development.json';

    if (!is_dir(dirname($store))) {
        mkdir(dirname($store), 0755, true);
    }

    $stored = [];

    foreach ($files as $path => $entry) {
        $stored[developmentStoreKey($base, $path)] = $entry;
    }

    file_put_contents($store, json_encode(['version' => $version, 'files' => $stored], JSON_THROW_ON_ERROR));

    return $store;
}

/**
 * The decoded store file.
 *
 * @return array{version: int, files: array<string, array<string, mixed>>}
 */
function developmentStoreRead(
    DevelopmentClassNames $store,
): array {
    return json_decode(file_get_contents($store->path()), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * The store entry that matches a file as it is now.
 *
 * @param list<string> $classNames
 *
 * @return array{modifiedTime: int, size: int, classNames: list<string>}
 */
function developmentStoreEntry(
    string $path,
    array $classNames,
): array {
    clearstatcache(true, $path);

    return ['modifiedTime' => filemtime($path), 'size' => filesize($path), 'classNames' => $classNames];
}

/**
 * Run the callback with error_log() pointed at a file and return the lines it wrote.
 *
 * @return list<string>
 */
function developmentStoreReports(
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
    ParsedFiles::clear();
    $this->base = sys_get_temp_dir() . '/marko_devnames_' . bin2hex(random_bytes(8));
    mkdir($this->base, 0755, true);
    $this->store = new DevelopmentClassNames(new ProjectPaths($this->base));
});

afterEach(function (): void {
    ParsedFiles::clear();
    developmentStoreRemove($this->base);
});

it('seeds class names for a file whose modified time and size match', function (): void {
    $source = developmentStoreSource($this->base, 'Source.php');
    developmentStoreWrite($this->base, [$source => developmentStoreEntry($source, ['Stored\\Name'])]);

    $this->store->load();

    expect(ParsedFiles::all())->toHaveKey($source)
        ->and(ParsedFiles::all()[$source]->classNames)->toBe(['Stored\\Name'])
        ->and(ParsedFiles::all()[$source]->namespace)->toBeNull()
        ->and(ParsedFiles::parseCount())->toBe(0);
});

it('does not seed a file whose modified time changed', function (): void {
    $source = developmentStoreSource($this->base, 'Source.php');
    developmentStoreWrite($this->base, [$source => developmentStoreEntry($source, ['Stored\\Name'])]);
    touch($source, filemtime($source) + 100);

    $this->store->load();

    expect(ParsedFiles::all())->toBeEmpty();
});

it('does not seed a file whose size changed', function (): void {
    $source = developmentStoreSource($this->base, 'Source.php');
    developmentStoreWrite($this->base, [$source => developmentStoreEntry($source, ['Stored\\Name'])]);
    $modifiedTime = filemtime($source);
    file_put_contents($source, '<?php class SourceWithALongerName {}');
    touch($source, $modifiedTime);

    $this->store->load();

    expect(ParsedFiles::all())->toBeEmpty();
});

it('does not seed a stored file that no longer exists', function (): void {
    $source = developmentStoreSource($this->base, 'Source.php');
    developmentStoreWrite($this->base, [$source => developmentStoreEntry($source, ['Stored\\Name'])]);
    unlink($source);

    $this->store->load();

    expect(ParsedFiles::all())->toBeEmpty();
});

it('seeds nothing and reports nothing when the store file is missing', function (): void {
    $reports = developmentStoreReports($this->base, fn () => $this->store->load());

    expect(ParsedFiles::all())->toBeEmpty()
        ->and($reports)->toBeEmpty();
});

it('seeds nothing and reports nothing when the store has another version', function (): void {
    $source = developmentStoreSource($this->base, 'Source.php');
    developmentStoreWrite(
        $this->base,
        [$source => developmentStoreEntry($source, ['Stored\\Name']), 'other' => 'a shape this version rejects'],
        1,
    );

    $reports = developmentStoreReports($this->base, fn () => $this->store->load());

    expect(ParsedFiles::all())->toBeEmpty()
        ->and($reports)->toBeEmpty();
});

it('saves the modified time, size and class names of every parsed file', function (): void {
    $first = developmentStoreSource($this->base, 'First.php');
    $second = developmentStoreSource($this->base, 'Second.php');
    $parser = new ClassFileParser();
    $parser->extractClassNames($first);
    $parser->extractClassNames($second);

    $this->store->save();

    $stored = developmentStoreRead($this->store);

    expect($stored)->toBe([
        'version' => 2,
        'files' => [
            'First.php' => developmentStoreEntry($first, ['Source']),
            'Second.php' => developmentStoreEntry($second, ['Source']),
        ],
    ]);
});

it(
    'stores a file inside the project root relative to it and any other file with its absolute path',
    function (): void {
        // A sibling whose name starts with the root's name is outside the root
        $other = $this->base . '-other';
        mkdir($other, 0755, true);

        try {
            $inside = developmentStoreSource($this->base, 'Source.php');
            $sibling = developmentStoreSource($other, 'Other.php');
            // As a root given with a trailing slash builds it: relative, it would read as "/Double.php"
            $doubled = developmentStoreSource($this->base, '/Double.php');
            // A legal name on macOS and Linux, whose "\" must not be rewritten
            $backslashed = developmentStoreSource($this->base, 'Back\\Slash.php');
            $paths = [$sibling, $doubled, $backslashed, $inside];
            $parser = new ClassFileParser();

            foreach ($paths as $path) {
                $parser->extractClassNames($path);
            }

            $this->store->save();
            $stored = developmentStoreRead($this->store);
            ParsedFiles::clear();
            new DevelopmentClassNames(new ProjectPaths($this->base))->load();
            $seeded = array_keys(ParsedFiles::all());
            sort($seeded);
            sort($paths);

            expect(array_keys($stored['files']))->toBe([$sibling, $doubled, 'Back\\Slash.php', 'Source.php'])
                ->and($seeded)->toBe($paths);
        } finally {
            developmentStoreRemove($other);
        }
    },
);

it('seeds a file stored under another project root', function (): void {
    $source = developmentStoreSource($this->base, 'Source.php');
    new ClassFileParser()->extractClassNames($source);
    $this->store->save();
    // The same project at another path, as a container and its host see one checkout
    $moved = $this->base . '_moved';
    mkdir(dirname($moved . '/storage/cache/discovery-development.json'), 0755, true);

    try {
        copy($source, "$moved/Source.php");
        touch("$moved/Source.php", filemtime($source));
        $store = new DevelopmentClassNames(new ProjectPaths($moved));
        copy($this->store->path(), $store->path());
        $writtenAt = time() - 3600;
        touch($store->path(), $writtenAt);
        ParsedFiles::clear();
        clearstatcache();

        $store->load();
        $seeded = ParsedFiles::all();
        $store->save();
        clearstatcache(true, $store->path());

        expect(array_keys($seeded))->toBe(["$moved/Source.php"])
            ->and($seeded["$moved/Source.php"]->path)->toBe("$moved/Source.php")
            ->and($seeded["$moved/Source.php"]->classNames)->toBe(['Source'])
            ->and(filemtime($store->path()))->toBe($writtenAt);
    } finally {
        developmentStoreRemove($moved);
    }
});

it('saves the modified time a file had when it was parsed, not when the store is saved', function (): void {
    $source = developmentStoreSource($this->base, 'Source.php');
    new ClassFileParser()->extractClassNames($source);
    $parsedTime = filemtime($source);
    touch($source, $parsedTime + 100);

    $this->store->save();

    $stored = developmentStoreRead($this->store);

    expect($stored['files']['Source.php']['modifiedTime'])->toBe($parsedTime);
});

it('keeps a seeded file in the store when another file is added', function (): void {
    $seeded = developmentStoreSource($this->base, 'Seeded.php');
    developmentStoreWrite($this->base, [$seeded => developmentStoreEntry($seeded, ['Stored\\Name'])]);
    $this->store->load();
    $added = developmentStoreSource($this->base, 'Added.php');
    new ClassFileParser()->extractClassNames($added);

    $this->store->save();

    $stored = developmentStoreRead($this->store);

    expect($stored['files'])->toHaveCount(2)
        ->and($stored['files']['Seeded.php'])->toBe(developmentStoreEntry($seeded, ['Stored\\Name']))
        ->and($stored['files']['Added.php'])->toBe(developmentStoreEntry($added, ['Source']));
});

it('writes nothing when no entry changed since load', function (): void {
    $first = developmentStoreSource($this->base, 'First.php');
    $second = developmentStoreSource($this->base, 'Second.php');
    // Stored in the opposite order of the record below: order is not a difference
    $store = developmentStoreWrite($this->base, [
        $second => developmentStoreEntry($second, ['Source']),
        $first => developmentStoreEntry($first, ['Source']),
    ]);
    $writtenAt = time() - 3600;
    touch($store, $writtenAt);
    new ClassFileParser()->extractClassNames($first);
    $this->store->load();

    $this->store->save();

    clearstatcache(true, $store);

    expect(filemtime($store))->toBe($writtenAt);
});

it('drops a deleted file from the store on the next save', function (): void {
    $kept = developmentStoreSource($this->base, 'Kept.php');
    $deleted = developmentStoreSource($this->base, 'Deleted.php');
    developmentStoreWrite($this->base, [
        $kept => developmentStoreEntry($kept, ['Source']),
        $deleted => developmentStoreEntry($deleted, ['Source']),
    ]);
    unlink($deleted);
    $this->store->load();

    $this->store->save();

    $stored = developmentStoreRead($this->store);

    expect(array_keys($stored['files']))->toBe(['Kept.php']);
});

it('reports a corrupt store and seeds nothing', function (string $content, string $reason): void {
    $source = developmentStoreSource($this->base, 'Source.php');
    $store = developmentStoreWrite($this->base, []);
    // %s is an entry that is fine on its own: one bad entry must keep it from being seeded too
    file_put_contents($store, str_replace(
        '%s',
        json_encode($source) . ':' . json_encode(developmentStoreEntry($source, ['Stored\\Name'])),
        $content,
    ));

    $reports = developmentStoreReports($this->base, fn () => $this->store->load());

    expect(ParsedFiles::all())->toBeEmpty()
        ->and($reports)->toHaveCount(1)
        ->and($reports[0])->toContain($store)
        ->toContain($reason);
})->with([
    'invalid JSON' => ['{"version":2,', 'Syntax error'],
    'not an object' => ['"a string"', 'not an object'],
    'no version' => ['{"files":{}}', "'version'"],
    'files not an object' => ['{"version":2,"files":"none"}', "'files'"],
    'an entry that is not an object' => ['{"version":2,"files":{%s,"/bad.php":1}}', '/bad.php'],
    'a path that is not a string' => [
        '{"version":2,"files":{%s,"7":{"modifiedTime":1,"size":1,"classNames":[]}}}',
        '7',
    ],
    'an entry with a wrong type' => [
        '{"version":2,"files":{%s,"/bad.php":{"modifiedTime":"1","size":1,"classNames":[]}}}',
        '/bad.php',
    ],
    'a size with a wrong type' => [
        '{"version":2,"files":{%s,"/bad.php":{"modifiedTime":1,"size":null,"classNames":[]}}}',
        '/bad.php',
    ],
    'class names that are not a list' => [
        '{"version":2,"files":{%s,"/bad.php":{"modifiedTime":1,"size":1,"classNames":{"a":"A"}}}}',
        '/bad.php',
    ],
    'a class name that is not a string' => [
        '{"version":2,"files":{%s,"/bad.php":{"modifiedTime":1,"size":1,"classNames":[1]}}}',
        '/bad.php',
    ],
]);

it('reports an unreadable store and seeds nothing', function (): void {
    // A directory in the place of the file cannot be read, whoever runs the test
    mkdir($this->store->path(), 0755, true);

    $reports = developmentStoreReports($this->base, fn () => $this->store->load());

    expect(ParsedFiles::all())->toBeEmpty()
        ->and($reports)->toHaveCount(1)
        ->and($reports[0])->toContain($this->store->path())
        ->toContain('Is a directory');
});

it('reports an unwritable store without throwing', function (): void {
    // A file where the storage directory belongs cannot be written through, whoever runs the test
    file_put_contents($this->base . '/storage', '');
    new ClassFileParser()->extractClassNames(developmentStoreSource($this->base, 'Source.php'));

    $reports = developmentStoreReports($this->base, function (): void {
        $this->store->load();
        $this->store->save();
    });

    expect($reports)->toHaveCount(1)
        ->and($reports[0])->toContain($this->store->path())
        ->toContain('Not a directory');
});

it('saves the store when another process creates the directory first', function (): void {
    new ClassFileParser()->extractClassNames(developmentStoreSource($this->base, 'Source.php'));
    $store = new class (new ProjectPaths($this->base)) extends DevelopmentClassNames
    {
        protected function createDirectory(
            string $directory,
        ): void {
            // The other process, between the is_dir() check and our own mkdir()
            mkdir($directory, 0755, true);
            parent::createDirectory($directory);
        }
    };

    $reports = developmentStoreReports($this->base, fn () => $store->save());

    expect($reports)->toBeEmpty()
        ->and(is_file($store->path()))->toBeTrue();
});

it('reports a path it cannot encode without throwing', function (): void {
    ParsedFiles::seed(new ParsedFile("/not-utf-8-\xB1.php", 1, 1, [], null));

    $reports = developmentStoreReports($this->base, fn () => $this->store->save());

    expect($reports)->toHaveCount(1)
        ->and($reports[0])->toContain($this->store->path())
        ->toContain('UTF-8');
});

it('reports a full disk without throwing', function (): void {
    ParsedFiles::seed(new ParsedFile('/Source.php', 1, 1, [], null));
    stream_wrapper_register('marko-full-disk', DevelopmentStoreFullDisk::class);

    try {
        $store = new DevelopmentClassNames(new ProjectPaths('marko-full-disk://project'));
        $reports = developmentStoreReports($this->base, fn () => $store->save());
    } finally {
        stream_wrapper_unregister('marko-full-disk');
    }

    expect($reports)->toHaveCount(1)
        ->and($reports[0])->toContain($store->path())
        ->toContain('possibly out of free disk space');
});

it('reports the reason of a failed write that raises no warning', function (): void {
    ParsedFiles::seed(new ParsedFile('/Source.php', 1, 1, [], null));
    stream_wrapper_register('marko-failed-write', DevelopmentStoreFailedWrite::class);

    try {
        $store = new DevelopmentClassNames(new ProjectPaths('marko-failed-write://project'));
        $reports = developmentStoreReports($this->base, fn () => $store->save());
    } finally {
        stream_wrapper_unregister('marko-failed-write');
    }

    expect($reports)->toHaveCount(1)
        ->and($reports[0])->toContain($store->path())
        ->toContain('more data than requested');
});

it('leaves no temp file behind after a save', function (): void {
    new ClassFileParser()->extractClassNames(developmentStoreSource($this->base, 'Source.php'));
    $directory = dirname($this->store->path());
    // A directory in the place of the store lets the temp file be written and makes the rename fail
    mkdir($this->store->path(), 0755, true);

    $reports = developmentStoreReports($this->base, fn () => $this->store->save());
    $afterFailedRename = scandir($directory);

    rmdir($this->store->path());
    $this->store->save();

    expect($reports)->toHaveCount(1)
        ->and($afterFailedRename)->toBe(['.', '..', 'discovery-development.json'])
        ->and(scandir($directory))->toBe(['.', '..', 'discovery-development.json']);
});

it('removes the store file on clear and does nothing when it is absent', function (): void {
    $store = developmentStoreWrite($this->base, []);

    $this->store->clear();
    clearstatcache(true, $store);
    $existsAfterClear = file_exists($store);
    $this->store->clear();

    expect($existsAfterClear)->toBeFalse()
        ->and(file_exists($store))->toBeFalse();
});

it('throws when the store cannot be removed on clear', function (): void {
    // A directory in the place of the file cannot be unlinked, whoever runs the test
    mkdir($this->store->path(), 0755, true);

    expect(fn () => $this->store->clear())
        ->toThrow(DiscoveryCacheException::class, "'{$this->store->path()}' could not be written");
});
