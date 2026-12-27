<?php

declare(strict_types=1);

use Marko\Core\Discovery\ClassFileParser;
use Marko\Core\Discovery\ParsedFile;
use Marko\Core\Discovery\ParsedFiles;

/**
 * Write PHP source to a temporary file, run the callback on its path, then remove it.
 */
function parsedFilesWithSource(
    string $code,
    callable $callback,
): void {
    $tempDir = sys_get_temp_dir() . '/marko_parsed_' . bin2hex(random_bytes(8));
    mkdir($tempDir, 0755, true);
    $path = $tempDir . '/Source.php';
    file_put_contents($path, $code);

    try {
        $callback($path);
    } finally {
        if (is_file($path)) {
            unlink($path);
        }

        rmdir($tempDir);
    }
}

beforeEach(function (): void {
    ParsedFiles::clear();
});

afterEach(function (): void {
    ParsedFiles::clear();
});

it('tokenizes a file once when two parsers extract its class names', function (): void {
    parsedFilesWithSource('<?php namespace App; class Once {}', function (string $path): void {
        new ClassFileParser()->extractClassNames($path);
        new ClassFileParser()->extractClassNames($path);

        expect(ParsedFiles::parseCount())->toBe(1);
    });
});

it('returns the same class names from the record as from a fresh parse', function (): void {
    $code = '<?php namespace App\One { class Alpha {} interface Beta {} } namespace App\Two { trait Gamma {} }';

    parsedFilesWithSource($code, function (string $path): void {
        $fresh = new ClassFileParser()->extractClassNames($path);
        $recorded = new ClassFileParser()->extractClassNames($path);

        expect($fresh)->toBe(['App\\One\\Alpha', 'App\\One\\Beta', 'App\\Two\\Gamma'])
            ->and($recorded)->toBe($fresh)
            ->and(ParsedFiles::all()[$path]->classNames)->toBe($fresh);
    });
});

it('reuses the parse of extractClassNames for declaredNamespace', function (): void {
    parsedFilesWithSource('<?php namespace App\Reports; class Report {}', function (string $path): void {
        new ClassFileParser()->extractClassNames($path);

        // Same size and modified time: only a second read of the source could see the new namespace
        $modifiedTime = (int) filemtime($path);
        file_put_contents($path, '<?php namespace App\Renamed; class Report {}');
        touch($path, $modifiedTime);

        $namespace = new ClassFileParser()->declaredNamespace($path);

        expect($namespace)->toBe('App\\Reports')
            ->and(ParsedFiles::parseCount())->toBe(1)
            ->and(ParsedFiles::all()[$path]->namespace)->toBe('App\\Reports');
    });
});

it(
    'returns the first namespace of a file with several namespaces after its class names were extracted',
    function (): void {
        $code = '<?php namespace App\First { class Alpha {} } namespace App\Second { class Beta {} }';

        parsedFilesWithSource($code, function (string $path): void {
            new ClassFileParser()->extractClassNames($path);

            expect(new ClassFileParser()->declaredNamespace($path))->toBe('App\\First');
        });
    },
);

it('parses once to complete a seeded entry that has no namespace', function (): void {
    parsedFilesWithSource('<?php namespace App\Reports; class Report {}', function (string $path): void {
        ParsedFiles::seed(new ParsedFile(
            $path,
            (int) filemtime($path),
            (int) filesize($path),
            ['App\\Reports\\Report'],
            null,
        ));

        expect(ParsedFiles::parseCount())->toBe(0)
            ->and(new ClassFileParser()->declaredNamespace($path))->toBe('App\\Reports')
            ->and(new ClassFileParser()->declaredNamespace($path))->toBe('App\\Reports')
            ->and(ParsedFiles::parseCount())->toBe(1)
            ->and(ParsedFiles::all()[$path]->namespace)->toBe('App\\Reports')
            ->and(ParsedFiles::all()[$path]->classNames)->toBe(['App\\Reports\\Report']);
    });
});

it('does not remember a file that does not exist', function (): void {
    $missing = sys_get_temp_dir() . '/marko_parsed_missing_' . bin2hex(random_bytes(8)) . '.php';
    $parser = new ClassFileParser();

    expect($parser->extractClassNames($missing))->toBeEmpty()
        ->and($parser->declaredNamespace($missing))->toBe('')
        ->and(ParsedFiles::find($missing))->toBeNull()
        ->and(ParsedFiles::all())->not->toHaveKey($missing);

    parsedFilesWithSource('<?php namespace App; class Deleted {}', function (string $path) use ($parser): void {
        $parser->extractClassNames($path);
        unlink($path);

        expect(ParsedFiles::find($path))->toBeNull()
            ->and($parser->extractClassNames($path))->toBeEmpty()
            ->and($parser->declaredNamespace($path))->toBe('');
    });
});

it('parses a file again when its size or modified time changed since it was recorded', function (): void {
    parsedFilesWithSource('<?php namespace App; class Before {}', function (string $path): void {
        $parser = new ClassFileParser();
        $parser->extractClassNames($path);
        $modifiedTime = (int) filemtime($path);

        // Another size, same modified time
        file_put_contents($path, '<?php namespace App; class AfterLonger {}');
        touch($path, $modifiedTime);
        $afterSizeChange = $parser->extractClassNames($path);

        // Same size, another modified time
        file_put_contents($path, '<?php namespace App; class OtherLonger {}');
        touch($path, $modifiedTime + 10);
        $afterTimeChange = $parser->extractClassNames($path);

        expect($afterSizeChange)->toBe(['App\\AfterLonger'])
            ->and($afterTimeChange)->toBe(['App\\OtherLonger'])
            ->and(ParsedFiles::parseCount())->toBe(3);
    });
});

it('parses a file again after the record is cleared', function (): void {
    parsedFilesWithSource('<?php namespace App; class Cleared {}', function (string $path): void {
        new ClassFileParser()->extractClassNames($path);
        ParsedFiles::clear();

        expect(ParsedFiles::all())->toBeEmpty()
            ->and(new ClassFileParser()->extractClassNames($path))->toBe(['App\\Cleared'])
            ->and(ParsedFiles::parseCount())->toBe(1);
    });
});

it('counts each tokenization it performs', function (): void {
    parsedFilesWithSource('<?php namespace App\Counted; class Counted {}', function (string $path): void {
        $parser = new ClassFileParser();
        $namespace = $parser->declaredNamespace($path);
        $countAfterNamespace = ParsedFiles::parseCount();
        $classNames = $parser->extractClassNames($path);

        expect($namespace)->toBe('App\\Counted')
            ->and($countAfterNamespace)->toBe(1)
            ->and($classNames)->toBe(['App\\Counted\\Counted'])
            ->and(ParsedFiles::parseCount())->toBe(1);

        parsedFilesWithSource('<?php class Second {}', function (string $second) use ($parser): void {
            $parser->extractClassNames($second);

            expect(ParsedFiles::parseCount())->toBe(2);
        });
    });
});
