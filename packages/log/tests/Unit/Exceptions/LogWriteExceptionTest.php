<?php

declare(strict_types=1);

use Marko\Log\Exceptions\LogException;
use Marko\Log\Exceptions\LogWriteException;

it('extends LogException', function () {
    $exception = LogWriteException::forPath('/var/log/app.log');

    expect($exception)->toBeInstanceOf(LogException::class);
});

it('creates exception for path', function () {
    $exception = LogWriteException::forPath('/var/log/app.log');

    expect($exception->getMessage())->toBe('Failed to write to log file')
        ->and($exception->getContext())->toContain('/var/log/app.log');
});

it('includes reason when provided', function () {
    $exception = LogWriteException::forPath(path: '/var/log/app.log', reason: 'Permission denied');

    expect($exception->getContext())->toContain('Permission denied');
});

it('provides suggestion to check directory', function () {
    $exception = LogWriteException::forPath('/var/log/app.log');

    expect($exception->getSuggestion())->toContain('writable');
});

it('creates exception for non-writable directory', function () {
    $exception = LogWriteException::directoryNotWritable('/var/log');

    expect($exception->getMessage())->toBe('Log directory is not writable')
        ->and($exception->getContext())->toContain('/var/log')
        ->and($exception->getSuggestion())->toContain('chmod');
});

it('creates exception for a stream, naming it and the reason', function () {
    $exception = LogWriteException::forStream(stream: 'php://stderr', reason: 'Broken pipe');

    expect($exception->getMessage())->toBe('Failed to write to log stream')
        ->and($exception->getContext())->toBe('Stream: php://stderr, Reason: Broken pipe')
        ->and($exception->getSuggestion())->toContain('open');
});

it('passes the previous exception through LogWriteException forStream', function () {
    $previous = new RuntimeException('Broken pipe');

    $exception = LogWriteException::forStream(stream: 'php://stderr', reason: 'Broken pipe', previous: $previous);

    expect($exception->getPrevious())->toBe($previous);
});

it('passes the reason and previous exception through LogWriteException directoryNotWritable', function () {
    $previous = new RuntimeException('Not a directory');

    $exception = LogWriteException::directoryNotWritable(
        path: '/var/log',
        reason: 'Not a directory',
        previous: $previous,
    );

    expect($exception->getPrevious())->toBe($previous)
        ->and($exception->getContext())->toBe('Directory: /var/log, Reason: Not a directory')
        ->and(LogWriteException::directoryNotWritable('/var/log')->getContext())->toBe('Directory: /var/log');
});
