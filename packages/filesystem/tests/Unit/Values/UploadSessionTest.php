<?php

declare(strict_types=1);

use Marko\Filesystem\Exceptions\UploadException;
use Marko\Filesystem\Values\UploadSession;

it('counts the parts of an upload and gives each part its exact length', function (): void {
    $exact = new UploadSession('a.bin', 'u1', 20, 10);
    $remainder = new UploadSession('a.bin', 'u1', 25, 10);
    $single = new UploadSession('a.bin', 'u1', 5, 10);

    expect($exact->partCount())->toBe(2)
        ->and($exact->partLength(1))->toBe(10)
        ->and($exact->partLength(2))->toBe(10)
        ->and($remainder->partCount())->toBe(3)
        ->and($remainder->partLength(2))->toBe(10)
        ->and($remainder->partLength(3))->toBe(5)
        ->and($single->partCount())->toBe(1)
        ->and($single->partLength(1))->toBe(5);
});

it('refuses an upload size or part size below one byte', function (): void {
    expect(fn () => new UploadSession('a.bin', 'u1', 0, 10))
        ->toThrow(UploadException::class, 'size')
        ->and(fn () => new UploadSession('a.bin', 'u1', 10, 0))
        ->toThrow(UploadException::class, 'part size');
});

it('refuses a part number outside the upload', function (): void {
    $session = new UploadSession('a.bin', 'u1', 25, 10);

    expect(fn () => $session->partLength(0))
        ->toThrow(UploadException::class, 'part number 0')
        ->and(fn () => $session->partLength(4))
        ->toThrow(UploadException::class, 'part number 4');
});
