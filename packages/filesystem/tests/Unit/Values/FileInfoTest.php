<?php

declare(strict_types=1);

use Marko\Filesystem\Values\FileInfo;

it('stores path correctly', function () {
    $info = new FileInfo(
        'uploads/file.txt',
        1024,
        1234567890,
        'text/plain',
        false,
        'public',
    );

    expect($info->path)->toBe('uploads/file.txt');
});

it('stores size correctly', function () {
    $info = new FileInfo(
        'file.txt',
        2048,
        1234567890,
        'text/plain',
        false,
        'public',
    );

    expect($info->size)->toBe(2048);
});

it('stores lastModified correctly', function () {
    $info = new FileInfo(
        'file.txt',
        1024,
        1234567890,
        'text/plain',
        false,
        'public',
    );

    expect($info->lastModified)->toBe(1234567890);
});

it('stores mimeType correctly', function () {
    $info = new FileInfo(
        'image.png',
        1024,
        1234567890,
        'image/png',
        false,
        'public',
    );

    expect($info->mimeType)->toBe('image/png');
});

it('identifies files correctly', function () {
    $info = new FileInfo(
        'file.txt',
        1024,
        1234567890,
        'text/plain',
        false,
        'public',
    );

    expect($info->isFile())->toBeTrue()
        ->and($info->isDirectory)->toBeFalse();
});

it('identifies directories correctly', function () {
    $info = new FileInfo(
        'uploads',
        0,
        1234567890,
        'directory',
        true,
        'public',
    );

    expect($info->isDirectory)->toBeTrue()
        ->and($info->isFile())->toBeFalse();
});

it('identifies public visibility', function () {
    $info = new FileInfo(
        'file.txt',
        1024,
        1234567890,
        'text/plain',
        false,
        'public',
    );

    expect($info->isPublic())->toBeTrue()
        ->and($info->isPrivate())->toBeFalse();
});

it('identifies private visibility', function () {
    $info = new FileInfo(
        'file.txt',
        1024,
        1234567890,
        'text/plain',
        false,
        'private',
    );

    expect($info->isPrivate())->toBeTrue()
        ->and($info->isPublic())->toBeFalse();
});

it('returns basename correctly', function () {
    $info = new FileInfo(
        'uploads/documents/report.pdf',
        1024,
        1234567890,
        'application/pdf',
        false,
        'public',
    );

    expect($info->basename())->toBe('report.pdf');
});

it('returns extension correctly', function () {
    $info = new FileInfo(
        'uploads/image.jpeg',
        1024,
        1234567890,
        'image/jpeg',
        false,
        'public',
    );

    expect($info->extension())->toBe('jpeg');
});

it('returns directory correctly', function () {
    $info = new FileInfo(
        'uploads/documents/report.pdf',
        1024,
        1234567890,
        'application/pdf',
        false,
        'public',
    );

    expect($info->directory())->toBe('uploads/documents');
});

it('is neither public nor private when the visibility is not known', function () {
    $info = new FileInfo(
        'file.txt',
        1024,
        1234567890,
        'text/plain',
        false,
        null,
    );

    expect($info->visibility)->toBeNull()
        ->and($info->isPublic())->toBeFalse()
        ->and($info->isPrivate())->toBeFalse();
});
