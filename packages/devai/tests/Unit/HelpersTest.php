<?php

declare(strict_types=1);

use Marko\Core\Support\ErrorCapture;

describe('devaiRemoveDir', function (): void {
    it('removes a directory containing a symlink to an outside directory without warnings', function (): void {
        $dir = devaiTempDir();
        $outside = devaiTempDir();

        try {
            symlink($outside, $dir . '/link');

            ErrorCapture::run($reason, fn () => devaiRemoveDir($dir));

            expect($reason)->toBeNull()
                ->and(file_exists($dir))->toBeFalse();
        } finally {
            devaiRemoveDir($dir);
            devaiRemoveDir($outside);
        }
    });

    it('leaves the target of a symlinked directory intact', function (): void {
        $dir = devaiTempDir();
        $outside = devaiTempDir();

        try {
            file_put_contents($outside . '/keep.txt', 'keep');
            symlink($outside, $dir . '/link');

            ErrorCapture::run($reason, fn () => devaiRemoveDir($dir));

            expect(is_dir($outside))->toBeTrue()
                ->and(file_get_contents($outside . '/keep.txt'))->toBe('keep');
        } finally {
            devaiRemoveDir($dir);
            devaiRemoveDir($outside);
        }
    });

    it('removes a dangling symlink', function (): void {
        $dir = devaiTempDir();

        try {
            symlink($dir . '/missing-target', $dir . '/link');

            ErrorCapture::run($reason, fn () => devaiRemoveDir($dir));

            expect($reason)->toBeNull()
                ->and(file_exists($dir))->toBeFalse()
                ->and(is_link($dir . '/link'))->toBeFalse();
        } finally {
            devaiRemoveDir($dir);
        }
    });
});
