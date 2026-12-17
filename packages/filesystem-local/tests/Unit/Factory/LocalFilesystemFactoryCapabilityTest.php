<?php

declare(strict_types=1);

use Marko\Core\Container\Container;
use Marko\Core\Path\ProjectPaths;
use Marko\Filesystem\Contracts\DirectUploadInterface;
use Marko\Filesystem\Contracts\FilesystemInterface;
use Marko\Filesystem\Contracts\RangedReadInterface;
use Marko\Filesystem\Contracts\TemporaryUrlInterface;
use Marko\Filesystem\Exceptions\FilesystemException;
use Marko\Filesystem\Local\Factory\LocalFilesystemFactory;

it('names the setting and the package a disk needs for temporary URLs', function (): void {
    $factory = new LocalFilesystemFactory(new ProjectPaths('/project'), new Container());
    $withoutRouting = new class (new ProjectPaths('/project'), new Container()) extends LocalFilesystemFactory
    {
        protected function signerInstalled(): bool
        {
            return false;
        }
    };
    $disk = $this->createStub(FilesystemInterface::class);
    $thrown = static function (LocalFilesystemFactory $factory, array $config) use ($disk): string {
        try {
            $factory->createCapability(TemporaryUrlInterface::class, 'docs', $disk, $config);
        } catch (FilesystemException $e) {
            return implode("\n", [$e->getMessage(), $e->getContext(), $e->getSuggestion()]);
        }

        return '';
    };

    expect($thrown($factory, ['driver' => 'local', 'path' => 'storage']))
        ->toContain('docs')
        ->toContain('signed_urls')
        ->and($thrown($factory, ['driver' => 'local', 'path' => 'storage', 'signed_urls' => false]))
        ->toContain('docs')
        ->toContain('signed_urls')
        ->and($thrown($withoutRouting, ['driver' => 'local', 'path' => 'storage', 'signed_urls' => true]))
        ->toContain('docs')
        ->toContain('composer require marko/routing')
        ->and($factory->createCapability(RangedReadInterface::class, 'docs', $disk, ['signed_urls' => true]))
        ->toBeNull();
});

it(
    'names the capability that was asked for when signed URLs are not available',
    function (string $capability, string $asked, string $other): void {
        $withoutRouting = new class (new ProjectPaths('/project'), new Container()) extends LocalFilesystemFactory
        {
            protected function signerInstalled(): bool
            {
                return false;
            }
        };
        $factory = new LocalFilesystemFactory(new ProjectPaths('/project'), new Container());
        $disk = $this->createStub(FilesystemInterface::class);
        $thrown = static function (LocalFilesystemFactory $factory, bool $signedUrls) use ($capability, $disk): string {
            try {
                $factory->createCapability(
                    $capability,
                    'docs',
                    $disk,
                    ['driver' => 'local', 'path' => 'storage', 'signed_urls' => $signedUrls],
                );
            } catch (FilesystemException $e) {
                return implode("\n", [$e->getMessage(), $e->getContext(), $e->getSuggestion()]);
            }

            return '';
        };

        expect($thrown($factory, false))->toContain($asked)
            ->not->toContain($other)
            ->and($thrown($withoutRouting, true))->toContain($asked)
            ->not->toContain($other);
    },
)->with([
    'temporary URLs' => [TemporaryUrlInterface::class, 'temporary URLs', 'direct uploads'],
    'direct uploads' => [DirectUploadInterface::class, 'direct uploads', 'temporary URLs'],
]);

it(
    'names the uploads_path setting when it is missing, public or not usable',
    function (string $disk, array $settings, string $needle): void {
        $factory = new LocalFilesystemFactory(new ProjectPaths('/project'), new Container());
        $config = ['driver' => 'local', 'path' => 'storage/private', 'signed_urls' => true, ...$settings];
        $filesystem = $this->createStub(FilesystemInterface::class);
        $thrown = static function () use ($factory, $disk, $filesystem, $config): string {
            try {
                $factory->createCapability(DirectUploadInterface::class, $disk, $filesystem, $config);
            } catch (FilesystemException $e) {
                return implode("\n", [$e->getMessage(), $e->getContext(), $e->getSuggestion()]);
            }

            return '';
        };

        expect($thrown())->toContain('uploads_path')
            ->toContain($needle);
    },
)->with([
    'missing' => ['docs', [], "'uploads_path' => 'storage/uploads'"],
    'empty' => ['docs', ['uploads_path' => ''], "'uploads_path' => 'storage/uploads'"],
    'not a string' => ['docs', ['uploads_path' => ['storage']], "'uploads_path' => 'storage/uploads'"],
    'inside public' => ['docs', ['uploads_path' => 'public/uploads'], 'public'],
    'inside public by an absolute path' => ['docs', ['uploads_path' => '/project/public/../public/x'], 'public'],
    'inside the root of a public disk' => [
        'docs',
        ['public' => true, 'uploads_path' => 'storage/private/uploads'],
        'public disk',
    ],
    'a disk name with a slash' => ['a/b', ['uploads_path' => 'storage/uploads'], 'a/b'],
    'a disk name with dots' => ['..', ['uploads_path' => 'storage/uploads'], '..'],
]);
