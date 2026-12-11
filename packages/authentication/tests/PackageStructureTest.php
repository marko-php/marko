<?php

declare(strict_types=1);

it('creates marko/authentication package with valid composer.json', function (): void {
    $composerPath = dirname(__DIR__) . '/composer.json';

    expect(file_exists($composerPath))->toBeTrue()
        ->and(json_decode(file_get_contents($composerPath), true))->toBeArray();
});

it('has correct package name marko/authentication', function (): void {
    $composerPath = dirname(__DIR__) . '/composer.json';
    $composer = json_decode(file_get_contents($composerPath), true);

    expect($composer['name'])->toBe('marko/authentication');
});

it('has type marko-module in composer.json', function (): void {
    $composerPath = dirname(__DIR__) . '/composer.json';
    $composer = json_decode(file_get_contents($composerPath), true);

    expect($composer['type'])->toBe('marko-module');
});

it('has MIT license in composer.json', function (): void {
    $composerPath = dirname(__DIR__) . '/composer.json';
    $composer = json_decode(file_get_contents($composerPath), true);

    expect($composer['license'])->toBe('MIT');
});

it('has PSR-4 autoloading configured for Marko\Authentication namespace', function (): void {
    $composerPath = dirname(__DIR__) . '/composer.json';
    $composer = json_decode(file_get_contents($composerPath), true);

    expect($composer)->toHaveKey('autoload')
        ->and($composer['autoload'])->toHaveKey('psr-4')
        ->and($composer['autoload']['psr-4'])->toHaveKey('Marko\\Authentication\\')
        ->and($composer['autoload']['psr-4']['Marko\\Authentication\\'])->toBe('src/');
});

it('has src directory for source code', function (): void {
    $srcPath = dirname(__DIR__) . '/src';

    expect(is_dir($srcPath))->toBeTrue();
});

it('has tests directory for tests', function (): void {
    $testsPath = dirname(__DIR__) . '/tests';

    expect(is_dir($testsPath))->toBeTrue();
});

it('has config directory for default configuration', function (): void {
    $configPath = dirname(__DIR__) . '/config';

    expect(is_dir($configPath))->toBeTrue();
});

it('requires marko/config, marko/session and marko/routing', function (): void {
    $composer = json_decode(file_get_contents(dirname(__DIR__) . '/composer.json'), true);

    expect($composer['require'])->toHaveKey('marko/config')
        ->and($composer['require'])->toHaveKey('marko/session')
        ->and($composer['require'])->toHaveKey('marko/routing');
});
