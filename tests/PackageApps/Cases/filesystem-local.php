<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Filesystem\Contracts\FilesystemInterface;
use Marko\Filesystem\Contracts\FilesystemManagerInterface;
use Marko\Filesystem\Exceptions\PathException;
use Marko\Filesystem\Local\Filesystem\LocalFilesystem;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    use: function (Application $app): void {
        $filesystem = $app->container->get(FilesystemInterface::class);

        $filesystem->write('docs/hello.txt', 'Hello');

        expect($app->container->get(FilesystemManagerInterface::class)->disk())->toBeInstanceOf(LocalFilesystem::class)
            ->and(file_get_contents(getcwd() . '/storage/docs/hello.txt'))->toBe('Hello')
            ->and($filesystem->read('docs/hello.txt'))->toBe('Hello')
            ->and(fn () => $filesystem->write('../escaped.txt', 'out'))->toThrow(PathException::class, 'traversal')
            ->and(fn () => $filesystem->read('docs/../../escaped.txt'))->toThrow(PathException::class, 'traversal')
            ->and(file_exists(getcwd() . '/escaped.txt'))->toBeFalse();
    },
);
