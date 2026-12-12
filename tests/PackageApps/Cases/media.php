<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Media\Contracts\AttachmentInterface;
use Marko\Media\Contracts\MediaManagerInterface;
use Marko\Media\Contracts\MediaRepositoryInterface;
use Marko\Media\Contracts\UrlGeneratorInterface;
use Marko\Media\Exceptions\FileNotFoundException;
use Marko\Media\Value\UploadedFile;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    with: ['database-sqlite', 'filesystem-local'],
    files: [
        'config/database.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            return [
                'driver' => 'sqlite',
                'database' => 'storage/database.sqlite',
            ];
            PHP,
    ],
    use: function (Application $app): void {
        migratePackageApp($app);

        $project = getcwd();
        $upload = $project . '/storage/PIC.PNG';
        $bytes = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==',
        );
        file_put_contents($upload, $bytes);

        $manager = $app->container->get(MediaManagerInterface::class);
        $urls = $app->container->get(UrlGeneratorInterface::class);
        $attachments = $app->container->get(AttachmentInterface::class);
        $repository = $app->container->get(MediaRepositoryInterface::class);

        $media = $manager->upload(
            new UploadedFile('PIC.PNG', $upload, 'image/png', strlen($bytes), pathinfo('PIC.PNG', PATHINFO_EXTENSION)),
        );

        expect($media->id)->not->toBeNull()
            ->and($media->path)->toEndWith('.png')
            ->and($urls->url($media))->toBe('/storage/' . $media->path)
            ->and($manager->retrieve($media))->toBe($bytes);

        $attachments->attach($media, 'post', 7);

        expect($attachments->findByAttachable('post', 7))->toHaveCount(1)
            ->and($attachments->findByAttachable('post', '7')[0]->id)->toBe($media->id);

        $attachments->detach($media, 'post', 7);

        expect($attachments->findByAttachable('post', 7))->toBeEmpty();

        unlink($project . '/storage/public/' . $media->path);

        expect(fn () => $manager->retrieve($media))->toThrow(FileNotFoundException::class);

        $manager->delete($media);

        expect($repository->find($media->id))->toBeNull();
    },
);
