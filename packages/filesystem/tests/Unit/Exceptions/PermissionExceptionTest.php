<?php

declare(strict_types=1);

use Marko\Filesystem\Exceptions\FilesystemException;
use Marko\Filesystem\Exceptions\PermissionException;

it('extends FilesystemException', function () {
    $exception = PermissionException::cannotRead('file.txt');

    expect($exception)->toBeInstanceOf(FilesystemException::class);
});

it('creates cannot read exception', function () {
    $exception = PermissionException::cannotRead('secret.txt');

    expect($exception->getMessage())->toBe("Cannot read file: 'secret.txt'")
        ->and($exception->getContext())->toBe('File is not readable')
        ->and($exception->getSuggestion())->toContain('read access');
});

it('creates cannot write exception', function () {
    $exception = PermissionException::cannotWrite('/readonly/file.txt');

    expect($exception->getMessage())->toBe("Cannot write to: '/readonly/file.txt'")
        ->and($exception->getContext())->toBe('Directory or file is not writable')
        ->and($exception->getSuggestion())->toContain('write access');
});

it('creates cannot delete exception', function () {
    $exception = PermissionException::cannotDelete('protected.txt');

    expect($exception->getMessage())->toBe("Cannot delete: 'protected.txt'")
        ->and($exception->getContext())->toBe('Insufficient permissions to delete');
});

it('includes the reason and previous exception in a PermissionException when given', function () {
    $previous = new RuntimeException('stream failed');

    $read = PermissionException::cannotRead(path: 'a.txt', reason: 'Permission denied', previous: $previous);
    $write = PermissionException::cannotWrite(path: 'b.txt', reason: 'Disk full', previous: $previous);
    $delete = PermissionException::cannotDelete(path: 'c.txt', reason: 'Is a directory', previous: $previous);

    expect($read->getContext())->toBe('File is not readable: Permission denied')
        ->and($write->getContext())->toBe('Directory or file is not writable: Disk full')
        ->and($delete->getContext())->toBe('Insufficient permissions to delete: Is a directory')
        ->and($read->getPrevious())->toBe($previous)
        ->and($write->getPrevious())->toBe($previous)
        ->and($delete->getPrevious())->toBe($previous);
});
