<?php

declare(strict_types=1);

use Marko\Cache\Exceptions\CacheException;

it('stores message correctly', function () {
    $exception = new CacheException('Test error');

    expect($exception->getMessage())->toBe('Test error');
});

it('stores context correctly', function () {
    $exception = new CacheException(message: 'Test error', context: 'test context');

    expect($exception->getContext())->toBe('test context');
});

it('stores suggestion correctly', function () {
    $exception = new CacheException(message: 'Test error', context: 'context', suggestion: 'try this');

    expect($exception->getSuggestion())->toBe('try this');
});

it('stores code correctly', function () {
    $exception = new CacheException(message: 'Test error', context: '', suggestion: '', code: 123);

    expect($exception->getCode())->toBe(123);
});

it('stores previous exception correctly', function () {
    $previous = new Exception('Previous error');
    $exception = new CacheException(message: 'Test error', context: '', suggestion: '', code: 0, previous: $previous);

    expect($exception->getPrevious())->toBe($previous);
});

it('has empty context by default', function () {
    $exception = new CacheException('Test error');

    expect($exception->getContext())->toBe('');
});

it('has empty suggestion by default', function () {
    $exception = new CacheException('Test error');

    expect($exception->getSuggestion())->toBe('');
});
