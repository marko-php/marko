<?php

declare(strict_types=1);

use Marko\Core\Exceptions\UnsupportedFeatureExceptionInterface;
use Marko\Filesystem\Contracts\DirectUploadInterface;
use Marko\Filesystem\Exceptions\FilesystemException;
use Marko\Filesystem\Exceptions\UnsupportedFilesystemFeatureException;

it('names the capability, the disk and the driver when a disk lacks a capability', function (): void {
    $exception = UnsupportedFilesystemFeatureException::capability(
        capability: DirectUploadInterface::class,
        disk: 'uploads',
        driver: 'local',
    );

    expect($exception)->toBeInstanceOf(FilesystemException::class)
        ->toBeInstanceOf(UnsupportedFeatureExceptionInterface::class)
        ->and($exception->getMessage())->toContain('DirectUploadInterface')
        ->toContain("'uploads'")
        ->toContain('local')
        ->and($exception->getFeature())->toBe(DirectUploadInterface::class)
        ->and($exception->getDriver())->toBe('local')
        ->and($exception->getContext())->toContain('uploads')
        ->and($exception->getSuggestion())->not->toBe('');

    $asInterface = static fn (UnsupportedFeatureExceptionInterface $e): string => $e->getDriver();

    expect($asInterface($exception))->toBe('local');
});
