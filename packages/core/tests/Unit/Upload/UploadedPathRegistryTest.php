<?php

declare(strict_types=1);

use Marko\Core\Upload\UploadedPathRegistry;

it('reports a registered path as registered and any other path as not registered', function (): void {
    $registry = new UploadedPathRegistry();
    $registry->register('/tmp/upload-a');

    expect($registry->isRegistered('/tmp/upload-a'))->toBeTrue()
        ->and($registry->isRegistered('/tmp/upload-b'))->toBeFalse()
        ->and($registry->isRegistered('/tmp/../tmp/upload-a'))->toBeFalse();
});

it('is inactive until activated', function (): void {
    $registry = new UploadedPathRegistry();
    $inactive = $registry->isActive();

    $registry->activate();
    $registry->activate();

    expect($inactive)->toBeFalse()
        ->and($registry->isActive())->toBeTrue();
});

it('forgets registered paths on reset but stays active', function (): void {
    $registry = new UploadedPathRegistry();
    $registry->activate();
    $registry->register('/tmp/upload-a');

    $registry->reset();

    expect($registry->isRegistered('/tmp/upload-a'))->toBeFalse()
        ->and($registry->isActive())->toBeTrue();
});
