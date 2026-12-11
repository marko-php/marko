<?php

declare(strict_types=1);

describe('Package Setup', function (): void {
    $composerJsonPath = dirname(__DIR__, 2) . '/composer.json';
    $composerJson = json_decode(file_get_contents($composerJsonPath), true);

    it('has valid composer.json with correct name', function () use ($composerJson): void {
        expect($composerJson['name'])->toBe('marko/errors-advanced');
    });

    it('depends on marko/errors', function () use ($composerJson): void {
        expect($composerJson['require'])->toHaveKey('marko/errors');
    });

    it('has PSR-4 autoload configuration', function () use ($composerJson): void {
        expect($composerJson['autoload']['psr-4'])->toHaveKey('Marko\\ErrorsAdvanced\\')
            ->and($composerJson['autoload']['psr-4']['Marko\\ErrorsAdvanced\\'])->toBe('src/');
    });

    it('has src directory structure', function (): void {
        $srcPath = dirname(__DIR__, 2) . '/src';
        expect(is_dir($srcPath))->toBeTrue();
    });

    it('has tests directory', function (): void {
        $testsPath = dirname(__DIR__, 2) . '/tests';
        expect(is_dir($testsPath))->toBeTrue();
    });
});
