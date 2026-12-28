<?php

declare(strict_types=1);

use Marko\Core\Discovery\ClassFileParser;
use Marko\Core\Discovery\DiscoveryScope;
use Marko\Core\Discovery\ParsedFiles;

/**
 * Write the files (relative path => contents) into a temporary directory, run the callback on it,
 * then remove the directory with everything in it.
 *
 * @param array<string, string> $files
 */
function discoveryScopeWithFiles(
    array $files,
    callable $callback,
): void {
    $tempDir = sys_get_temp_dir() . '/marko_scope_' . bin2hex(random_bytes(8));
    mkdir($tempDir, 0755, true);

    foreach ($files as $relativePath => $contents) {
        $path = "$tempDir/$relativePath";

        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        file_put_contents($path, $contents);
    }

    try {
        $callback($tempDir);
    } finally {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($tempDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }

        rmdir($tempDir);
    }
}

/**
 * The paths a new parser lists for a directory.
 *
 * @return list<string>
 */
function discoveryScopeListedPaths(
    string $directory,
): array {
    $paths = [];

    foreach (new ClassFileParser()->findPhpFiles($directory) as $file) {
        $paths[] = $file->getPathname();
    }

    return $paths;
}

afterEach(function (): void {
    DiscoveryScope::close();
});

it('walks a directory once when two parsers list its files inside a scope', function (): void {
    discoveryScopeWithFiles(['One.php' => '<?php', 'Nested/Two.php' => '<?php'], function (string $dir): void {
        DiscoveryScope::open();
        $walksBefore = DiscoveryScope::walkCount();

        $first = discoveryScopeListedPaths($dir);
        $second = discoveryScopeListedPaths($dir);

        expect(DiscoveryScope::walkCount() - $walksBefore)->toBe(1)
            ->and($first)->toHaveCount(2)
            ->and($second)->toBe($first);
    });
});

it(
    'shares the walk of a directory between findPhpFiles and findPhpFilesWithAttributes inside a scope',
    function (): void {
        discoveryScopeWithFiles(['One.php' => '<?php', 'Nested/Two.php' => '<?php'], function (string $dir): void {
            DiscoveryScope::open();
            $walksBefore = DiscoveryScope::walkCount();

            $every = discoveryScopeListedPaths($dir);
            $withAttributes = array_map(
                fn (SplFileInfo $file): string => $file->getPathname(),
                iterator_to_array(new ClassFileParser()->findPhpFilesWithAttributes($dir), false),
            );

            expect(DiscoveryScope::walkCount() - $walksBefore)->toBe(1)
                ->and($every)->toHaveCount(2)
                ->and($withAttributes)->toBe($every);
        });
    },
);

it('returns the same files in the same order from the scope as from a walk', function (): void {
    $files = [
        'Zeta.php' => '<?php',
        'Alpha.php' => '<?php',
        'notes.txt' => 'not listed',
        'Nested/Beta.php' => '<?php',
        'Nested/Deeper/Gamma.php' => '<?php',
        'Other/Delta.php' => '<?php',
    ];

    discoveryScopeWithFiles($files, function (string $dir): void {
        $walked = discoveryScopeListedPaths("$dir/");

        DiscoveryScope::open();
        $first = discoveryScopeListedPaths("$dir/");
        $served = iterator_to_array(new ClassFileParser()->findPhpFiles("$dir/"), false);

        expect($walked)->toHaveCount(5)
            ->and($first)->toBe($walked)
            ->and($served)->each->toBeInstanceOf(SplFileInfo::class)
            ->and(array_map(fn (SplFileInfo $file): string => $file->getPathname(), $served))->toBe($walked);
    });
});

it('walks a directory on every call when no scope is open', function (): void {
    discoveryScopeWithFiles(['One.php' => '<?php'], function (string $dir): void {
        $walksBefore = DiscoveryScope::walkCount();

        $first = discoveryScopeListedPaths($dir);
        file_put_contents("$dir/Two.php", '<?php');
        $second = discoveryScopeListedPaths($dir);

        expect(DiscoveryScope::isOpen())->toBeFalse()
            ->and(DiscoveryScope::walkCount() - $walksBefore)->toBe(2)
            ->and($first)->toHaveCount(1)
            ->and($second)->toHaveCount(2);
    });
});

it('reads a file once when two parsers read its source inside a scope', function (): void {
    discoveryScopeWithFiles(['One.php' => '<?php class One {}'], function (string $dir): void {
        DiscoveryScope::open();
        $readsBefore = DiscoveryScope::readCount();

        $first = new ClassFileParser()->readSource("$dir/One.php");
        $second = new ClassFileParser()->readSource("$dir/One.php");

        expect(DiscoveryScope::readCount() - $readsBefore)->toBe(1)
            ->and($first)->toBe('<?php class One {}')
            ->and($second)->toBe($first);
    });
});

it('reads a file on every call when no scope is open', function (): void {
    discoveryScopeWithFiles(['One.php' => '<?php class One {}'], function (string $dir): void {
        $readsBefore = DiscoveryScope::readCount();

        $first = new ClassFileParser()->readSource("$dir/One.php");
        $second = new ClassFileParser()->readSource("$dir/One.php");

        expect(DiscoveryScope::isOpen())->toBeFalse()
            ->and(DiscoveryScope::readCount() - $readsBefore)->toBe(2)
            ->and($first)->toBe('<?php class One {}')
            ->and($second)->toBe($first)
            ->and(DiscoveryScope::source(
                "$dir/One.php",
                (int) filemtime("$dir/One.php"),
                (int) filesize("$dir/One.php"),
            ))->toBeNull();
    });
});

it('lists every file inside a scope after an earlier caller stopped at the first one', function (): void {
    $files = ['One.php' => '<?php', 'Two.php' => '<?php', 'Nested/Three.php' => '<?php'];

    discoveryScopeWithFiles($files, function (string $dir): void {
        DiscoveryScope::open();
        $walksBefore = DiscoveryScope::walkCount();

        $firstPath = null;

        foreach (new ClassFileParser()->findPhpFiles($dir) as $file) {
            $firstPath = $file->getPathname();

            break;
        }

        $listed = discoveryScopeListedPaths($dir);

        expect($listed)->toHaveCount(3)
            ->and($listed[0])->toBe($firstPath)
            ->and(DiscoveryScope::walkCount() - $walksBefore)->toBe(1);
    });
});

it('reads a file again inside a scope when its size or modified time changed', function (): void {
    discoveryScopeWithFiles(['One.php' => '<?php class Before {}'], function (string $dir): void {
        $path = "$dir/One.php";
        $parser = new ClassFileParser();
        DiscoveryScope::open();
        $readsBefore = DiscoveryScope::readCount();
        $parser->readSource($path);
        $modifiedTime = (int) filemtime($path);

        // Another size, same modified time
        file_put_contents($path, '<?php class AfterLonger {}');
        touch($path, $modifiedTime);
        $afterSizeChange = $parser->readSource($path);

        // Same size, another modified time
        file_put_contents($path, '<?php class OtherLonger {}');
        touch($path, $modifiedTime + 10);
        $afterTimeChange = $parser->readSource($path);

        expect($afterSizeChange)->toBe('<?php class AfterLonger {}')
            ->and($afterTimeChange)->toBe('<?php class OtherLonger {}')
            ->and($parser->readSource($path))->toBe($afterTimeChange)
            ->and(DiscoveryScope::readCount() - $readsBefore)->toBe(3);
    });
});

it('does not remember a file that was gone when it was read', function (): void {
    discoveryScopeWithFiles([], function (string $dir): void {
        $path = "$dir/Later.php";
        $parser = new ClassFileParser();
        DiscoveryScope::open();
        $readsBefore = DiscoveryScope::readCount();

        $first = $parser->readSource($path);
        $second = $parser->readSource($path);
        $readsWhileGone = DiscoveryScope::readCount() - $readsBefore;
        file_put_contents($path, '<?php class Later {}');
        $afterCreation = $parser->readSource($path);
        unlink($path);
        $afterRemoval = $parser->readSource($path);

        expect($first)->toBe('')
            ->and($second)->toBe('')
            ->and($readsWhileGone)->toBe(2)
            ->and($afterCreation)->toBe('<?php class Later {}')
            ->and($afterRemoval)->toBe('');
    });
});

it('reads a file once when a scope serves both readSource and extractClassNames', function (): void {
    discoveryScopeWithFiles(['One.php' => '<?php namespace App; class One {}'], function (string $dir): void {
        ParsedFiles::clear();
        DiscoveryScope::open();
        $readsBefore = DiscoveryScope::readCount();

        new ClassFileParser()->readSource("$dir/One.php");
        $classNames = new ClassFileParser()->extractClassNames("$dir/One.php");

        expect($classNames)->toBe(['App\\One'])
            ->and(ParsedFiles::parseCount())->toBe(1)
            ->and(DiscoveryScope::readCount() - $readsBefore)->toBe(1);
    });
});

it('releases the listings and sources when the scope closes', function (): void {
    discoveryScopeWithFiles(['One.php' => '<?php class One {}'], function (string $dir): void {
        $path = "$dir/One.php";
        $modifiedTime = (int) filemtime($path);
        $size = (int) filesize($path);
        DiscoveryScope::open();
        discoveryScopeListedPaths($dir);
        discoveryScopeListedPaths("$dir/Missing");
        new ClassFileParser()->readSource($path);
        $heldListing = DiscoveryScope::listing($dir);
        $heldMissingListing = DiscoveryScope::listing("$dir/Missing");
        $heldSource = DiscoveryScope::source($path, $modifiedTime, $size);

        DiscoveryScope::close();
        DiscoveryScope::close();

        expect($heldListing)->toBe([$path])
            ->and($heldSource)->toBe('<?php class One {}')
            ->and($heldMissingListing)->toBeNull()
            ->and(DiscoveryScope::isOpen())->toBeFalse()
            ->and(DiscoveryScope::listing($dir))->toBeNull()
            ->and(DiscoveryScope::source($path, $modifiedTime, $size))->toBeNull();
    });
});

it('resets the walk and read counts when a scope opens', function (): void {
    discoveryScopeWithFiles(['One.php' => '<?php class One {}'], function (string $dir): void {
        $path = "$dir/One.php";
        DiscoveryScope::open();
        discoveryScopeListedPaths($dir);
        new ClassFileParser()->readSource($path);
        DiscoveryScope::close();
        $walksAfterClose = DiscoveryScope::walkCount();
        $readsAfterClose = DiscoveryScope::readCount();

        DiscoveryScope::open();
        $walksAfterOpen = DiscoveryScope::walkCount();
        $readsAfterOpen = DiscoveryScope::readCount();
        discoveryScopeListedPaths($dir);
        new ClassFileParser()->readSource($path);
        DiscoveryScope::open();

        expect($walksAfterClose)->toBeGreaterThan(0)
            ->and($readsAfterClose)->toBeGreaterThan(0)
            ->and($walksAfterOpen)->toBe(0)
            ->and($readsAfterOpen)->toBe(0)
            ->and(DiscoveryScope::walkCount())->toBe(0)
            ->and(DiscoveryScope::readCount())->toBe(0)
            ->and(DiscoveryScope::listing($dir))->toBeNull()
            ->and(DiscoveryScope::source($path, (int) filemtime($path), (int) filesize($path)))->toBeNull();
    });
});
