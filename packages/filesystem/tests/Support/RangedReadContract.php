<?php

declare(strict_types=1);

namespace Marko\Filesystem\Tests\Support;

use Closure;
use Marko\Filesystem\Contracts\RangedReadInterface;
use Marko\Filesystem\Exceptions\FileNotFoundException;
use Marko\Filesystem\Exceptions\FileRangeException;

/**
 * One contract suite every RangedReadInterface implementation runs, so the
 * drivers cannot drift apart. Call RangedReadContract::register() from a test
 * file in the driver package; the cases are registered on that file.
 */
class RangedReadContract
{
    private const int FILE_BLOCKS = 25000;

    /**
     * A file of 200,000 bytes in which every 8-byte block is different, so a
     * range that starts or ends one byte off cannot go unnoticed. It is longer
     * than three 64 KB chunks.
     */
    public static function contents(): string
    {
        $blocks = [];

        for ($index = 0; $index < self::FILE_BLOCKS; $index++) {
            $blocks[] = sprintf('%08d', $index);
        }

        return implode('', $blocks);
    }

    /**
     * @param Closure(string, string): RangedReadInterface $makeDisk Returns a disk holding the contents at the path
     * @param (Closure(): void)|null $cleanUp Runs after every test
     */
    public static function register(
        string $diskName,
        Closure $makeDisk,
        ?Closure $cleanUp = null,
    ): void {
        describe("$diskName ranged read contract", function () use ($makeDisk, $cleanUp): void {
            afterEach(function () use ($cleanUp): void {
                if ($cleanUp !== null) {
                    $cleanUp();
                }
            });

            it('reads exactly the requested bytes', function () use ($makeDisk): void {
                $contents = RangedReadContract::contents();
                $disk = $makeDisk('data/blocks.bin', $contents);

                expect(RangedReadContract::collect($disk->readRange('data/blocks.bin', 0, 10)))
                    ->toBe(substr($contents, 0, 10))
                    ->and(RangedReadContract::collect($disk->readRange('data/blocks.bin', 1000, 500)))
                    ->toBe(substr($contents, 1000, 500))
                    ->and(RangedReadContract::collect($disk->readRange('data/blocks.bin', 65530, 20)))
                    ->toBe(substr($contents, 65530, 20))
                    ->and(RangedReadContract::collect($disk->readRange('data/blocks.bin', 199000)))
                    ->toBe(substr($contents, 199000))
                    ->and(RangedReadContract::collect($disk->readRange('data/blocks.bin', 60000)))
                    ->toBe(substr($contents, 60000))
                    ->and(RangedReadContract::collect($disk->readRange('data/blocks.bin', 199990, 5000)))
                    ->toBe(substr($contents, 199990));
            });

            it(
                'refuses a negative offset, a length below one and an offset past the end',
                function () use ($makeDisk): void {
                    $disk = $makeDisk('data/blocks.bin', RangedReadContract::contents());

                    expect(fn () => $disk->readRange('data/blocks.bin', -1, 10))
                        ->toThrow(FileRangeException::class)
                        ->and(fn () => $disk->readRange('data/blocks.bin', 0, 0))
                        ->toThrow(FileRangeException::class)
                        ->and(fn () => $disk->readRange('data/blocks.bin', 0, -5))
                        ->toThrow(FileRangeException::class)
                        ->and(fn () => $disk->readRange('data/blocks.bin', 200000))
                        ->toThrow(FileRangeException::class)
                        ->and(fn () => $disk->readRange('data/blocks.bin', 999999, 10))
                        ->toThrow(FileRangeException::class);
                },
            );

            it('throws for a missing file at the call, not at the first chunk', function () use ($makeDisk): void {
                $disk = $makeDisk('data/blocks.bin', RangedReadContract::contents());

                expect(fn () => $disk->readRange('data/missing.bin', 0, 10))
                    ->toThrow(FileNotFoundException::class)
                    ->and(fn () => $disk->readRange('data/missing.bin', 0))
                    ->toThrow(FileNotFoundException::class);
            });
        });
    }

    /**
     * @param iterable<string> $chunks
     */
    public static function collect(
        iterable $chunks,
    ): string {
        $bytes = '';

        foreach ($chunks as $chunk) {
            $bytes .= $chunk;
        }

        return $bytes;
    }
}
