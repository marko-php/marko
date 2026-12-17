<?php

declare(strict_types=1);

use Marko\Filesystem\Exceptions\FileRangeException;
use Marko\Filesystem\Exceptions\FilesystemException;

it('describes an invalid range, a range outside the file and a short read', function (): void {
    $invalid = FileRangeException::invalid('a.bin', -1, 0);
    $outside = FileRangeException::outsideFile('a.bin', 100, 50);
    $outsideUnknown = FileRangeException::outsideFile('a.bin', 100, null);
    $short = FileRangeException::shortRead('a.bin', 10, 4);

    expect($invalid)->toBeInstanceOf(FilesystemException::class)
        ->and($invalid->getMessage())->toContain('a.bin')
        ->toContain('offset -1')
        ->toContain('length 0')
        ->and($outside->getMessage())->toContain('a.bin')
        ->toContain('offset 100')
        ->toContain('50 bytes')
        ->and($outsideUnknown->getMessage())->toContain('offset 100')
        ->and($short->getMessage())->toContain('a.bin')
        ->toContain('10')
        ->toContain('4')
        ->and($invalid->getSuggestion())->not->toBe('')
        ->and($outside->getSuggestion())->not->toBe('')
        ->and($short->getSuggestion())->not->toBe('');
});
