<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Filesystem\Contracts\DirectUploadInterface;
use Marko\Filesystem\Contracts\FilesystemInterface;
use Marko\Filesystem\Contracts\FilesystemManagerInterface;
use Marko\Filesystem\Contracts\TemporaryUrlInterface;
use Marko\Filesystem\Exceptions\FilesystemException;
use Marko\Filesystem\S3\Filesystem\S3Filesystem;
use Marko\Tests\PackageApps\PackageCase;
use Time\Duration;

// Server driver: the case checks the wiring and the failure against a closed port. No test of the
// integration-services group reads or writes a real bucket.
return new PackageCase(
    files: [
        'config/filesystem.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            return [
                'default' => 's3',
                'disks' => [
                    's3' => [
                        'driver' => 's3',
                        'bucket' => 'marko-test',
                        'region' => 'us-east-1',
                        'key' => 's3-key',
                        'secret' => 's3-secret-0a1b2c3d',
                        'endpoint' => 'http://127.0.0.1:1',
                        'path_style_endpoint' => true,
                    ],
                ],
            ];
            PHP,
    ],
    use: function (Application $app): void {
        $disk = $app->container->get(FilesystemManagerInterface::class)->disk('s3');
        $filesystem = $app->container->get(FilesystemInterface::class);
        $failures = [];

        $calls = [
            'write' => fn () => $filesystem->write('docs/a.txt', 'Hello'),
            'read' => fn () => $filesystem->read('docs/a.txt'),
        ];

        foreach ($calls as $action => $call) {
            try {
                $call();
            } catch (FilesystemException $exception) {
                $failures[$action] = $exception;
            }
        }

        $manager = $app->container->get(FilesystemManagerInterface::class);
        $temporaryUrl = $manager->capability(TemporaryUrlInterface::class, 's3')->temporaryUrl(
            'docs/a.txt',
            Duration::fromMinutes(5),
        );

        try {
            $manager->capability(DirectUploadInterface::class, 's3')->beginUpload('docs/big.bin', 10, 10);
        } catch (FilesystemException $exception) {
            $failures['beginUpload'] = $exception;
        }

        expect($disk)->toBeInstanceOf(S3Filesystem::class)
            ->and($temporaryUrl)->toStartWith('http://127.0.0.1:1/marko-test/docs/a.txt?')
            ->and($temporaryUrl)->toContain('X-Amz-Signature=')
            ->and($failures['beginUpload']->getMessage())->toBe("Failed to begin an upload to: 'docs/big.bin'")
            ->and($failures['beginUpload']->getContext())->toContain('127.0.0.1:1')
            ->and($failures['beginUpload']->getContext())->not->toContain('s3-secret-0a1b2c3d')
            ->and(array_keys($failures))->toBe(['write', 'read', 'beginUpload'])
            ->and($failures['write']::class)->toBe(FilesystemException::class)
            ->and($failures['write']->getMessage())->toBe("Failed to write file: 'docs/a.txt'")
            ->and($failures['write']->getContext())->toContain('127.0.0.1:1')
            ->and($failures['read']::class)->toBe(FilesystemException::class)
            ->and($failures['read']->getMessage())->toBe("Failed to read file: 'docs/a.txt'")
            ->and($failures['read']->getContext())->toContain('127.0.0.1:1')
            ->and($failures['write']->getContext() . $failures['read']->getContext())->not->toContain(
                's3-secret-0a1b2c3d',
            );
    },
);
