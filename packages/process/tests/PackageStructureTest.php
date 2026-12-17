<?php

declare(strict_types=1);

$composer = json_decode(file_get_contents(dirname(__DIR__) . '/composer.json'), true);

it('has a valid composer.json named marko/process', function () use ($composer): void {
    expect($composer)->toBeArray()
        ->and($composer['name'])->toBe('marko/process')
        ->and($composer['type'])->toBe('marko-module')
        ->and($composer['license'])->toBe('MIT');
});

it('has no hardcoded version in composer.json', function () use ($composer): void {
    expect($composer)->not->toHaveKey('version');
});

it('requires marko/core and php 8.6', function () use ($composer): void {
    expect($composer['require']['php'])->toBe('^8.6.0')
        ->and($composer['require']['marko/core'])->toBe('self.version');
});

it('does not hard-require ext-posix but suggests it', function () use ($composer): void {
    expect($composer['require'])->not->toHaveKey('ext-posix')
        ->and($composer['suggest'])->toHaveKey('ext-posix');
});

it('has PSR-4 autoloading for Marko\Process', function () use ($composer): void {
    expect($composer['autoload']['psr-4']['Marko\\Process\\'])->toBe('src/')
        ->and($composer['autoload-dev']['psr-4']['Marko\\Process\\Tests\\'])->toBe('tests/');
});

it('is marked as a marko module', function () use ($composer): void {
    expect($composer['extra']['marko']['module'])->toBeTrue();
});
