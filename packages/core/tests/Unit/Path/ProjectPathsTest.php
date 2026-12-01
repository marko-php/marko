<?php

declare(strict_types=1);

use Marko\Core\Path\ProjectPaths;

it('treats Unix, Windows drive and UNC paths as absolute', function (string $path): void {
    expect(ProjectPaths::isAbsolute($path))->toBeTrue();
})->with([
    'unix' => '/var/cache/views',
    'unix root' => '/',
    'windows drive with backslash' => 'C:\\cache\\views',
    'windows drive with forward slash' => 'C:/cache/views',
    'lowercase windows drive' => 'd:\\cache',
    'unc share' => '\\\\server\\share\\views',
]);

it('treats relative paths as not absolute', function (string $path): void {
    expect(ProjectPaths::isAbsolute($path))->toBeFalse();
})->with([
    'plain relative' => 'storage/views',
    'dot relative' => './storage/views',
    'parent relative' => '../views',
    'windows backslash relative' => 'storage\\views',
    'drive-relative without separator' => 'C:views',
    'empty string' => '',
]);

it('returns absolute paths unchanged from resolve', function (string $path): void {
    $paths = new ProjectPaths('/srv/app');

    expect($paths->resolve($path))->toBe($path);
})->with([
    'unix' => '/var/cache/views',
    'windows drive with backslash' => 'C:\\cache\\views',
    'windows drive with forward slash' => 'C:/cache/views',
    'unc share' => '\\\\server\\share\\views',
]);

it('joins relative paths onto the project base path', function (): void {
    $paths = new ProjectPaths('/srv/app');

    expect($paths->resolve('storage/views'))->toBe('/srv/app/storage/views');
});

it('reports a relative path under public as inside the public directory', function (): void {
    $paths = new ProjectPaths('/srv/app');

    expect($paths->isInsidePublicDirectory('public/logs'))->toBeTrue();
});

it('reports the public directory itself as inside', function (): void {
    $paths = new ProjectPaths('/srv/app');

    expect($paths->isInsidePublicDirectory('public'))->toBeTrue();
});

it('reports an absolute path under the project public directory as inside', function (): void {
    $paths = new ProjectPaths('/srv/app');

    expect($paths->isInsidePublicDirectory('/srv/app/public/logs'))->toBeTrue();
});

it('collapses dot and dot-dot segments before checking', function (): void {
    $paths = new ProjectPaths('/srv/app');

    expect($paths->isInsidePublicDirectory('./public/../public/x'))->toBeTrue()
        ->and($paths->isInsidePublicDirectory('storage/../public//logs'))->toBeTrue()
        ->and($paths->isInsidePublicDirectory('public/../storage/logs'))->toBeFalse();
});

it('does not treat a sibling directory whose name starts with public as inside', function (): void {
    $paths = new ProjectPaths('/srv/app');

    expect($paths->isInsidePublicDirectory('publicity/logs'))->toBeFalse()
        ->and($paths->isInsidePublicDirectory('/srv/app/public_html'))->toBeFalse();
});

it('never reports a stream path as inside the public directory', function (): void {
    $paths = new ProjectPaths('/srv/app');

    expect($paths->isInsidePublicDirectory('/srv/app/public/vfs://logs'))->toBeFalse();
});

it('normalizes a path lexically without touching the filesystem', function (): void {
    expect(ProjectPaths::normalize('/srv//app/./storage/../logs/'))->toBe('/srv/app/logs')
        ->and(ProjectPaths::normalize('/../../x'))->toBe('/x')
        ->and(ProjectPaths::normalize('/..'))->toBe('/')
        ->and(ProjectPaths::normalize('/does/not/exist'))->toBe('/does/not/exist');
});

it('returns the normalized public directory of the project', function (): void {
    expect((new ProjectPaths('/srv/app/'))->publicDirectory())->toBe('/srv/app/public')
        ->and((new ProjectPaths('/srv/app'))->publicDirectory())->toBe('/srv/app/public');
});
