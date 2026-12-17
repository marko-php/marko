<?php

declare(strict_types=1);

use Marko\Log\File\Rotation\RotationStrategyInterface;
use Marko\Log\File\Rotation\SizeRotation;

function createTempRotationDir(): string
{
    $dir = sys_get_temp_dir() . '/marko-rotation-test-' . bin2hex(random_bytes(8));
    mkdir($dir, 0755, true);

    return $dir;
}

function cleanupRotationDir(
    string $dir,
): void {
    if (!is_dir($dir)) {
        return;
    }

    $files = glob($dir . '/*');

    if ($files !== false) {
        foreach ($files as $file) {
            unlink($file);
        }
    }

    rmdir($dir);
}

it('implements RotationStrategyInterface', function () {
    $rotation = new SizeRotation();

    expect($rotation)->toBeInstanceOf(RotationStrategyInterface::class);
});

it('returns base file path when file does not exist', function () {
    $dir = createTempRotationDir();
    $rotation = new SizeRotation(maxSize: 1024);

    $path = $rotation->getCurrentPath($dir, 'app');

    expect($path)->toBe("$dir/app.log");

    cleanupRotationDir($dir);
});

it('returns base file path when under max size', function () {
    $dir = createTempRotationDir();
    file_put_contents("$dir/app.log", 'Small content');

    $rotation = new SizeRotation(maxSize: 1024);
    $path = $rotation->getCurrentPath($dir, 'app');

    expect($path)->toBe("$dir/app.log");

    cleanupRotationDir($dir);
});

it('returns rotated path when base file exceeds max size', function () {
    $dir = createTempRotationDir();
    // Create file larger than max size
    file_put_contents("$dir/app.log", str_repeat('x', 100));

    $rotation = new SizeRotation(maxSize: 50);
    $path = $rotation->getCurrentPath($dir, 'app');

    expect($path)->toBe("$dir/app.1.log");

    cleanupRotationDir($dir);
});

it('returns next available rotated path', function () {
    $dir = createTempRotationDir();
    file_put_contents("$dir/app.log", str_repeat('x', 100));
    file_put_contents("$dir/app.1.log", str_repeat('x', 100));

    $rotation = new SizeRotation(maxSize: 50);
    $path = $rotation->getCurrentPath($dir, 'app');

    expect($path)->toBe("$dir/app.2.log");

    cleanupRotationDir($dir);
});

it('indicates rotation not needed for non-existent file', function () {
    $rotation = new SizeRotation(maxSize: 1024);

    expect($rotation->needsRotation('/non/existent/file.log'))->toBeFalse();
});

it('indicates rotation not needed for small file', function () {
    $dir = createTempRotationDir();
    file_put_contents("$dir/app.log", 'Small');

    $rotation = new SizeRotation(maxSize: 1024);

    expect($rotation->needsRotation("$dir/app.log"))->toBeFalse();

    cleanupRotationDir($dir);
});

it('indicates rotation needed for large file', function () {
    $dir = createTempRotationDir();
    file_put_contents("$dir/app.log", str_repeat('x', 200));

    $rotation = new SizeRotation(maxSize: 100);

    expect($rotation->needsRotation("$dir/app.log"))->toBeTrue();

    cleanupRotationDir($dir);
});

it('uses default max size of 10MB', function () {
    $rotation = new SizeRotation();

    $dir = createTempRotationDir();
    // File under 10MB should not need rotation
    file_put_contents("$dir/app.log", str_repeat('x', 1000));

    expect($rotation->needsRotation("$dir/app.log"))->toBeFalse();

    cleanupRotationDir($dir);
});

it('owns only the size files of its channel', function (string $channel, string $name, bool $owned) {
    $rotation = new SizeRotation();

    expect($rotation->ownsFile('/var/log/' . $name, $channel))->toBe($owned);
})->with([
    'the base file' => ['app', 'app.log', true],
    'a numbered file' => ['app', 'app.1.log', true],
    'a two digit number' => ['app', 'app.12.log', true],
    'a daily file' => ['app', 'app-2026-01-01.log', false],
    'a word instead of a number' => ['app', 'app.old.log', false],
    'number zero' => ['app', 'app.0.log', false],
    'a leading zero' => ['app', 'app.01.log', false],
    'a compressed copy' => ['app', 'app.1.log.gz', false],
    'a trailing newline' => ['app', "app.log\n", false],
    'another channel' => ['app', 'api.log', false],
    'a regex character in the channel' => ['a.b', 'axb.log', false],
    'a channel with a slash' => ['api/app', 'api/app.1.log', true],
]);
