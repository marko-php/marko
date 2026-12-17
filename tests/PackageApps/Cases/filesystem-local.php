<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Filesystem\Contracts\DirectUploadInterface;
use Marko\Filesystem\Contracts\FilesystemInterface;
use Marko\Filesystem\Contracts\FilesystemManagerInterface;
use Marko\Filesystem\Contracts\TemporaryUrlInterface;
use Marko\Filesystem\Exceptions\PathException;
use Marko\Filesystem\Local\Filesystem\LocalFilesystem;
use Marko\Testing\Http\TestClient;
use Marko\Tests\PackageApps\PackageCase;
use Time\Duration;

return new PackageCase(
    with: ['security', 'session-file'],
    env: [
        'APP_URL' => 'https://localhost',
        'URL_SIGNING_KEY' => 'package-app-signing-key-0123456789abcdef',
    ],
    files: [
        'config/filesystem.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            return [
                'default' => 'local',
                'disks' => [
                    'local' => [
                        'driver' => 'local',
                        'path' => 'storage',
                        'public' => false,
                    ],
                    'signed' => [
                        'driver' => 'local',
                        'path' => 'storage/signed',
                        'public' => false,
                        'signed_urls' => true,
                        'uploads_path' => 'storage/uploads',
                    ],
                ],
            ];
            PHP,
    ],
    use: function (Application $app): void {
        $filesystem = $app->container->get(FilesystemInterface::class);

        $filesystem->write('docs/hello.txt', 'Hello');

        expect($app->container->get(FilesystemManagerInterface::class)->disk())->toBeInstanceOf(LocalFilesystem::class)
            ->and(file_get_contents(getcwd() . '/storage/docs/hello.txt'))->toBe('Hello')
            ->and($filesystem->read('docs/hello.txt'))->toBe('Hello')
            ->and(fn () => $filesystem->write('../escaped.txt', 'out'))->toThrow(PathException::class, 'traversal')
            ->and(fn () => $filesystem->read('docs/../../escaped.txt'))->toThrow(PathException::class, 'traversal')
            ->and(file_exists(getcwd() . '/escaped.txt'))->toBeFalse();

        $manager = $app->container->get(FilesystemManagerInterface::class);
        $client = TestClient::forApplication($app);
        $manager->disk('signed')->write('docs/signed.txt', 'Signed hello');

        $download = $client->get(
            $manager->capability(TemporaryUrlInterface::class, 'signed')->temporaryUrl(
                'docs/signed.txt',
                Duration::fromMinutes(5),
            ),
        );

        $uploads = $manager->capability(DirectUploadInterface::class, 'signed');
        $session = $uploads->beginUpload('videos/clip.bin', 10, 6);
        $sent = [];

        foreach ([1 => '012345', 2 => '6789'] as $number => $bytes) {
            $sent[$number] = $client->call(
                'PUT',
                $uploads->partUrl($session, $number, Duration::fromMinutes(5)),
                headers: ['Content-Type' => 'application/octet-stream'],
                body: $bytes,
            )->status();
        }

        $info = $uploads->completeUpload($session);

        expect($download->status())->toBe(200)
            ->and($download->streamedContent())->toBe('Signed hello')
            ->and($sent)->toBe([1 => 204, 2 => 204])
            ->and($info->size)->toBe(10)
            ->and(file_get_contents(getcwd() . '/storage/signed/videos/clip.bin'))->toBe('0123456789');
    },
);
