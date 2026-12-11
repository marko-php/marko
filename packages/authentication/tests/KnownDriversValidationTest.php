<?php

declare(strict_types=1);

use Marko\Testing\KnownDrivers\KnownDriversValidator;

$knownDriversPath = __DIR__ . '/../known-drivers.php';
$skeletonComposerPath = __DIR__ . '/../../skeleton/composer.json';

test(
    'skeleton suggest block contains all authentication drivers',
    function () use ($knownDriversPath, $skeletonComposerPath): void {
        KnownDriversValidator::assertSkeletonSuggestContainsAll($knownDriversPath, $skeletonComposerPath);
    },
);

test('every authentication driver follows marko slash prefix pattern', function () use ($knownDriversPath): void {
    KnownDriversValidator::assertDocsUrlsResolveToValidPattern($knownDriversPath);
});
