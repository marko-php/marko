<?php

declare(strict_types=1);

use Marko\Filesystem\Exceptions\FilesystemException;
use Marko\Filesystem\Exceptions\UploadException;
use Marko\Filesystem\Exceptions\UploadNotFoundException;
use Marko\Filesystem\Values\UploadSession;

it('lists the missing parts of an upload', function (): void {
    $session = new UploadSession('a.bin', 'u1', 40, 10);

    $exception = UploadException::partsMissing(session: $session, missingParts: [2, 4]);

    expect($exception)->toBeInstanceOf(FilesystemException::class)
        ->and($exception->getMessage())->toContain('a.bin')
        ->toContain('2, 4')
        ->and($exception->getContext())->toContain('u1')
        ->and($exception->getSuggestion())->not->toBe('');
});

it('tells an unknown upload apart from the other upload failures', function (): void {
    $exception = UploadNotFoundException::forId('u9');

    expect($exception)->toBeInstanceOf(UploadException::class)
        ->and($exception->getMessage())->toContain('u9')
        ->and($exception->getSuggestion())->not->toBe('');
});

it('names the expected and the received length of a wrongly sized part', function (): void {
    $session = new UploadSession('a.bin', 'u1', 40, 10);

    $exception = UploadException::partSizeMismatch(session: $session, partNumber: 3, expected: 10, actual: 7);

    expect($exception)->toBeInstanceOf(FilesystemException::class)
        ->and($exception->getMessage())->toContain('a.bin')
        ->toContain('part 3')
        ->toContain('10')
        ->toContain('7')
        ->and($exception->getContext())->toContain('u1')
        ->and($exception->getSuggestion())->toContain('part 3');
});
