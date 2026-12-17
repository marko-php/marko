<?php

declare(strict_types=1);

use Marko\Cache\Exceptions\CacheException;
use Marko\Cache\Exceptions\InvalidKeyException;

it('extends CacheException', function () {
    $exception = InvalidKeyException::forKey('lock:video');

    expect($exception)->toBeInstanceOf(CacheException::class);
});

it('creates exception for empty key', function () {
    $exception = InvalidKeyException::emptyKey();

    expect($exception->getMessage())->toBe('Cache key cannot be empty')
        ->and($exception->getContext())->toBe('An empty string was provided as cache key')
        ->and($exception->getSuggestion())->toBe('Provide a non-empty string as the cache key');
});

it('refuses an empty key', function () {
    expect(InvalidKeyException::isValidKey(''))->toBeFalse();
});

it('refuses a key that starts with the lock prefix', function () {
    $exception = InvalidKeyException::forKey('lock:video');

    expect(InvalidKeyException::isValidKey('lock:video'))->toBeFalse()
        ->and(InvalidKeyException::isValidKey('locks:video'))->toBeTrue()
        ->and(InvalidKeyException::isValidKey('my-lock:video'))->toBeTrue()
        ->and(InvalidKeyException::isValidKey('lock'))->toBeTrue()
        ->and($exception->getMessage())->toBe("Invalid cache key: 'lock:video'")
        ->and($exception->getContext())->toContain('lock:')
        ->and($exception->getSuggestion())->toContain('locks:');
});

it('accepts every character in a key', function (string $key) {
    expect(InvalidKeyException::isValidKey($key))->toBeTrue();
})->with([
    'colon' => 'user:42',
    'slash' => 'path/to/key',
    'backslash' => 'back\\slash',
    'asterisk' => 'wild*card',
    'question mark' => 'query?x',
    'double quote' => 'with"quotes',
    'angle brackets' => '<angle>',
    'pipe' => 'pipe|char',
    'braces' => '{braces}',
    'space' => 'with space',
    'newline' => "line\nbreak",
    'utf-8' => 'café-日本語',
    'zero' => '0',
]);
