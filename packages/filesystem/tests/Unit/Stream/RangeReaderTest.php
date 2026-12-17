<?php

declare(strict_types=1);

use Marko\Filesystem\Exceptions\FileRangeException;
use Marko\Filesystem\Stream\RangeReader;

it('reports a read that fails as a short read with its reason', function (): void {
    $file = sys_get_temp_dir() . '/range-reader-' . bin2hex(random_bytes(8));
    $handle = fopen($file, 'w');

    if ($handle === false) {
        throw new LogicException("Cannot open $file for writing");
    }

    try {
        // A write-only handle: fread() raises a notice and returns false.
        iterator_to_array(RangeReader::read($handle, 10, 'a.bin'));
    } catch (FileRangeException $exception) {
        expect($exception->getMessage())->toContain('a.bin')
            ->toContain('0 of 10')
            ->and($exception->getContext())->toContain('a.bin')
            ->toContain('fread()')
            ->and($exception->getSuggestion())->not->toBe('');

        return;
    } finally {
        unlink($file);
    }

    throw new LogicException('A failing read was not reported');
});
