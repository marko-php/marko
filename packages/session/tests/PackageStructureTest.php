<?php

declare(strict_types=1);
use Marko\Session\Contracts\FlashDataInterface;
use Marko\Session\Contracts\MessageResponderInterface;
use Marko\Session\Flash\MessageResponder;
use Marko\Session\Flash\SessionFlashData;

it('has a valid composer.json with correct package name marko/session', function (): void {
    $composerPath = dirname(__DIR__) . '/composer.json';

    expect(file_exists($composerPath))->toBeTrue()
        ->and(json_decode(file_get_contents($composerPath), true))->toBeArray()
        ->and(json_decode(file_get_contents($composerPath), true)['name'])->toBe('marko/session');
});

it('has correct description in composer.json', function (): void {
    $composerPath = dirname(__DIR__) . '/composer.json';
    $composer = json_decode(file_get_contents($composerPath), true);

    expect($composer['description'])->toBe('Session interfaces and infrastructure for Marko Framework');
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

it('has PSR-4 autoloading configured for Marko\\Session namespace', function (): void {
    $composerPath = dirname(__DIR__) . '/composer.json';
    $composer = json_decode(file_get_contents($composerPath), true);

    expect($composer)->toHaveKey('autoload')
        ->and($composer['autoload'])->toHaveKey('psr-4')
        ->and($composer['autoload']['psr-4'])->toHaveKey('Marko\\Session\\')
        ->and($composer['autoload']['psr-4']['Marko\\Session\\'])->toBe('src/');
});

it('has module.php that returns an array', function (): void {
    $modulePath = dirname(__DIR__) . '/module.php';

    expect(file_exists($modulePath))->toBeTrue();

    $config = require $modulePath;

    expect($config)->toBeArray();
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

it('has default session.php config file', function (): void {
    $configPath = dirname(__DIR__) . '/config/session.php';

    expect(file_exists($configPath))->toBeTrue();

    $config = require $configPath;

    expect($config)->toBeArray()
        ->and($config)->toHaveKey('lifetime')
        ->and($config)->toHaveKey('cookie');
});

it('ships a session config file without a driver key', function (): void {
    $config = require dirname(__DIR__) . '/config/session.php';

    expect($config)->toBeArray()
        ->and($config)->not->toHaveKey('driver')
        ->and($config)->toHaveKey('lifetime');
});

it('does not register any global middleware from the session interface package', function (): void {
    $module = require dirname(__DIR__) . '/module.php';

    expect($module['globalMiddleware'] ?? [])->toBeEmpty();
});

it('does not bind SessionInterface from the session interface package', function (): void {
    $module = require dirname(__DIR__) . '/module.php';

    expect(array_keys($module['singletons'] ?? []))->not->toContain('Marko\\Session\\Contracts\\SessionInterface');
});

it('binds FlashDataInterface to the session-backed implementation', function (): void {
    $module = require dirname(__DIR__) . '/module.php';

    expect($module['bindings'])->toMatchArray([
        FlashDataInterface::class => SessionFlashData::class,
    ]);
});

it('binds MessageResponderInterface to the message responder', function (): void {
    $module = require dirname(__DIR__) . '/module.php';

    expect($module['bindings'])->toMatchArray([
        MessageResponderInterface::class => MessageResponder::class,
    ]);
});

it('does not call setcookie directly', function (): void {
    $srcPath = dirname(__DIR__) . '/src';

    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($srcPath, FilesystemIterator::SKIP_DOTS),
    );

    $phpFiles = array_filter(
        iterator_to_array($files),
        fn (SplFileInfo $file): bool => $file->getExtension() === 'php',
    );

    $callsSetcookie = array_any(
        $phpFiles,
        fn (SplFileInfo $file): bool => str_contains((string) file_get_contents($file->getPathname()), 'setcookie('),
    );

    expect($callsSetcookie)->toBeFalse();
});
