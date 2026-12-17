<?php

declare(strict_types=1);

namespace Marko\Media\Tests\Service;

use Marko\Filesystem\Contracts\DirectoryListingInterface;
use Marko\Filesystem\Contracts\FilesystemInterface;
use Marko\Filesystem\Contracts\FilesystemManagerInterface;
use Marko\Filesystem\Exceptions\FileNotFoundException as FilesystemFileNotFoundException;
use Marko\Filesystem\Exceptions\FilesystemException;
use Marko\Filesystem\Values\DirectoryListing;
use Marko\Filesystem\Values\FileInfo;
use Marko\Media\Config\MediaConfig;
use Marko\Media\Contracts\MediaRepositoryInterface;
use Marko\Media\Contracts\UploadedFileCheckerInterface;
use Marko\Media\Entity\Media;
use Marko\Media\Exceptions\FileNotFoundException;
use Marko\Media\Exceptions\UploadException;
use Marko\Media\Service\MediaManager;
use Marko\Media\Value\UploadedFile;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;
use Throwable;

function makeJpegContent(): string
{
    // Minimal valid JPEG header (SOI + APP0 JFIF marker) so finfo detects image/jpeg
    return "\xff\xd8\xff\xe0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00";
}

function makeUploadedFile(
    string $name = 'photo.jpg',
    string $tmpPath = '',
    string $mimeType = 'image/jpeg',
    int $size = 1024,
    string $extension = 'jpg',
): UploadedFile {
    return new UploadedFile(
        name: $name,
        tmpPath: $tmpPath !== '' ? $tmpPath : createTempFile(makeJpegContent()),
        mimeType: $mimeType,
        size: $size,
        extension: $extension,
    );
}

function createTempFile(
    string $content = 'test data',
): string {
    $path = tempnam(sys_get_temp_dir(), 'marko_media_test_');
    file_put_contents($path, $content);

    return $path;
}

function makeMediaConfig(
    int $maxFileSize = 10485760,
    string $disk = 'public',
    array $allowedMimeTypes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'],
    array $allowedExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp'],
    array $mimeExtensionMap = ['image/jpeg' => ['jpg', 'jpeg'], 'image/png' => ['png'], 'image/gif' => ['gif'], 'image/webp' => ['webp']],
): MediaConfig {
    $configRepo = new FakeConfigRepository([
        'media.disk' => $disk,
        'media.max_file_size' => $maxFileSize,
        'media.allowed_mime_types' => $allowedMimeTypes,
        'media.allowed_extensions' => $allowedExtensions,
        'media.mime_extension_map' => $mimeExtensionMap,
    ]);

    return new MediaConfig($configRepo);
}

function createJpegTempFile(): string
{
    $path = tempnam(sys_get_temp_dir(), 'marko_media_jpeg_');
    // Minimal valid JPEG header (SOI + APP0 JFIF marker)
    $jpeg = "\xff\xd8\xff\xe0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00";
    file_put_contents($path, $jpeg);

    return $path;
}

function makeFilesystem(): FilesystemInterface
{
    return new class () implements FilesystemInterface
    {
        /** @var array<string, string> */
        public array $written = [];

        /** @var array<string> */
        public array $deleted = [];

        public function exists(
            string $path,
        ): bool {
            return isset($this->written[$path]);
        }

        public function isFile(
            string $path,
        ): bool {
            return isset($this->written[$path]);
        }

        public function isDirectory(
            string $path,
        ): bool {
            return false;
        }

        public function info(
            string $path,
        ): FileInfo {
            return new FileInfo(
                path: $path,
                size: strlen($this->written[$path] ?? ''),
                lastModified: time(),
                mimeType: 'application/octet-stream',
                isDirectory: false,
                visibility: 'public',
            );
        }

        public function read(
            string $path,
        ): string {
            return $this->written[$path] ?? '';
        }

        public function readStream(
            string $path,
        ): mixed {
            $stream = fopen('php://memory', 'r+');
            fwrite($stream, $this->written[$path] ?? '');
            rewind($stream);

            return $stream;
        }

        public function write(
            string $path,
            string $contents,
            array $options = [],
        ): bool {
            $this->written[$path] = $contents;

            return true;
        }

        public function writeStream(
            string $path,
            mixed $resource,
            array $options = [],
        ): bool {
            $this->written[$path] = stream_get_contents($resource);

            return true;
        }

        public function append(
            string $path,
            string $contents,
        ): bool {
            $this->written[$path] = ($this->written[$path] ?? '') . $contents;

            return true;
        }

        public function delete(
            string $path,
        ): bool {
            $this->deleted[] = $path;
            unset($this->written[$path]);

            return true;
        }

        public function copy(
            string $source,
            string $destination,
        ): bool {
            $this->written[$destination] = $this->written[$source] ?? '';

            return true;
        }

        public function move(
            string $source,
            string $destination,
        ): bool {
            $this->written[$destination] = $this->written[$source] ?? '';
            unset($this->written[$source]);

            return true;
        }

        public function size(
            string $path,
        ): int {
            return strlen($this->written[$path] ?? '');
        }

        public function lastModified(
            string $path,
        ): int {
            return time();
        }

        public function mimeType(
            string $path,
        ): string {
            return 'application/octet-stream';
        }

        public function listDirectory(
            string $path = '/',
        ): DirectoryListingInterface {
            return new DirectoryListing([]);
        }

        public function makeDirectory(
            string $path,
        ): bool {
            return true;
        }

        public function deleteDirectory(
            string $path,
        ): bool {
            return true;
        }

        public function setVisibility(
            string $path,
            string $visibility,
        ): bool {
            return true;
        }

        public function visibility(
            string $path,
        ): string {
            return 'public';
        }
    };
}

/**
 * @param array<string, FilesystemInterface> $disks
 */
function makeFilesystemManager(
    array $disks,
): FilesystemManagerInterface {
    return new class ($disks) implements FilesystemManagerInterface
    {
        /** @var array<string> */
        public array $requested = [];

        /**
         * @param array<string, FilesystemInterface> $fakeDisks
         */
        public function __construct(
            private array $fakeDisks,
        ) {}

        public function useDisk(
            ?string $name,
            FilesystemInterface $disk,
        ): void {
            $this->fakeDisks[(string) $name] = $disk;
        }

        public function capability(
            string $capability,
            ?string $disk = null,
        ): object {
            throw new FilesystemException(
                message: "Fake filesystem manager has no capability $capability",
                context: 'Fake filesystem manager',
                suggestion: 'Media does not ask for disk capabilities',
            );
        }

        public function disk(
            ?string $name = null,
        ): FilesystemInterface {
            $this->requested[] = (string) $name;

            return $this->fakeDisks[$name] ?? throw new FilesystemException(
                message: "Disk '$name' is not configured",
                context: 'Fake filesystem manager',
                suggestion: 'Pass the disk to makeFilesystemManager()',
            );
        }
    };
}

function makeUploadedFileChecker(
    bool $trusted = true,
): UploadedFileCheckerInterface {
    return new readonly class ($trusted) implements UploadedFileCheckerInterface
    {
        public function __construct(
            private bool $trusted,
        ) {}

        public function isTrusted(
            string $tmpPath,
        ): bool {
            return $this->trusted;
        }
    };
}

function makeRepository(): MediaRepositoryInterface
{
    return new class () implements MediaRepositoryInterface
    {
        /** @var array<int, Media> */
        public array $saved = [];

        /** @var array<int> */
        public array $deleted = [];

        private int $nextId = 1;

        public function save(
            Media $media,
        ): Media {
            $media->id = $this->nextId++;
            $this->saved[$media->id] = $media;

            return $media;
        }

        public function delete(
            int $id,
        ): void {
            $this->deleted[] = $id;
            unset($this->saved[$id]);
        }

        public function find(
            int $id,
        ): ?Media {
            return $this->saved[$id] ?? null;
        }

        /**
         * @param array<int> $ids
         * @return array<Media>
         */
        public function findMany(
            array $ids,
        ): array {
            return array_values(array_filter(
                array_map(fn (int $id) => $this->saved[$id] ?? null, $ids),
                fn ($m) => $m !== null,
            ));
        }
    };
}

it('validates file size against configured maximum and throws UploadException', function (): void {
    $filesystem = makeFilesystem();
    $config = makeMediaConfig(maxFileSize: 1000);
    $repository = makeRepository();
    $file = makeUploadedFile(size: 2000);

    $manager = new MediaManager(
        filesystemManager: makeFilesystemManager(['public' => $filesystem]),
        config: $config,
        repository: $repository,
        clock: new FakeClock(),
        uploadedFileChecker: makeUploadedFileChecker(),
    );

    expect(fn () => $manager->upload($file))
        ->toThrow(UploadException::class);
});

it('validates MIME type against configured whitelist and throws UploadException', function (): void {
    $filesystem = makeFilesystem();
    $config = makeMediaConfig(allowedMimeTypes: ['image/jpeg', 'image/png']);
    $repository = makeRepository();
    // File content is plain text — finfo detects text/plain, which is not in the allowlist
    $file = new UploadedFile(
        name: 'document.txt',
        tmpPath: createTempFile('plain text content'),
        mimeType: 'text/plain',
        size: 100,
        extension: 'txt',
    );

    $manager = new MediaManager(
        filesystemManager: makeFilesystemManager(['public' => $filesystem]),
        config: $config,
        repository: $repository,
        clock: new FakeClock(),
        uploadedFileChecker: makeUploadedFileChecker(),
    );

    expect(fn () => $manager->upload($file))
        ->toThrow(UploadException::class);
});

it('validates file extension against configured whitelist and throws UploadException', function (): void {
    $filesystem = makeFilesystem();
    $config = makeMediaConfig(allowedExtensions: ['jpg', 'png']);
    $repository = makeRepository();
    $file = makeUploadedFile(mimeType: 'image/gif', extension: 'gif');

    $manager = new MediaManager(
        filesystemManager: makeFilesystemManager(['public' => $filesystem]),
        config: $config,
        repository: $repository,
        clock: new FakeClock(),
        uploadedFileChecker: makeUploadedFileChecker(),
    );

    expect(fn () => $manager->upload($file))
        ->toThrow(UploadException::class);
});

it('creates Media entity record after successful upload', function (): void {
    $filesystem = makeFilesystem();
    $config = makeMediaConfig();
    $repository = makeRepository();
    $file = makeUploadedFile(name: 'image.jpg', mimeType: 'image/jpeg', size: 2048, extension: 'jpg');

    $manager = new MediaManager(
        filesystemManager: makeFilesystemManager(['public' => $filesystem]),
        config: $config,
        repository: $repository,
        clock: new FakeClock(),
        uploadedFileChecker: makeUploadedFileChecker(),
    );

    $media = $manager->upload($file);

    expect($media->id)->not->toBeNull()
        ->and($media->originalFilename)->toBe('image.jpg')
        ->and($media->mimeType)->toBe('image/jpeg')
        ->and($media->size)->toBe(2048)
        ->and($media->disk)->toBe('public')
        ->and($media->path)->not->toBeEmpty()
        ->and($repository->saved)->toHaveCount(1);
});

it('deletes file from storage and removes entity record on delete', function (): void {
    $filesystem = makeFilesystem();
    $config = makeMediaConfig();
    $repository = makeRepository();
    $file = makeUploadedFile();

    $manager = new MediaManager(
        filesystemManager: makeFilesystemManager(['public' => $filesystem]),
        config: $config,
        repository: $repository,
        clock: new FakeClock(),
        uploadedFileChecker: makeUploadedFileChecker(),
    );

    $media = $manager->upload($file);
    $storedPath = $media->path;
    $mediaId = $media->id;

    expect($filesystem->written)->toHaveKey($storedPath);

    $manager->delete($media);

    expect($filesystem->written)->not->toHaveKey($storedPath)
        ->and($filesystem->deleted)->toContain($storedPath)
        ->and($repository->deleted)->toContain($mediaId);
});

it('retrieves file contents from storage via Media entity path and disk', function (): void {
    $filesystem = makeFilesystem();
    $config = makeMediaConfig();
    $repository = makeRepository();
    $jpegContent = makeJpegContent();
    $tmpPath = createTempFile($jpegContent);
    $file = makeUploadedFile(tmpPath: $tmpPath);

    $manager = new MediaManager(
        filesystemManager: makeFilesystemManager(['public' => $filesystem]),
        config: $config,
        repository: $repository,
        clock: new FakeClock(),
        uploadedFileChecker: makeUploadedFileChecker(),
    );

    $media = $manager->upload($file);

    $contents = $manager->retrieve($media);

    expect($contents)->toBe($jpegContent);
});

it('uploads a file to the configured disk via filesystem interface', function (): void {
    $filesystem = makeFilesystem();
    $config = makeMediaConfig();
    $repository = makeRepository();
    $file = makeUploadedFile();

    $manager = new MediaManager(
        filesystemManager: makeFilesystemManager(['public' => $filesystem]),
        config: $config,
        repository: $repository,
        clock: new FakeClock(),
        uploadedFileChecker: makeUploadedFileChecker(),
    );

    $media = $manager->upload($file);

    expect($media)->toBeInstanceOf(Media::class)
        ->and($filesystem->written)->not->toBeEmpty();
});

it(
    'derives the MIME type from file content via finfo and ignores the caller-supplied mimeType during upload',
    function (): void {
        $filesystem = makeFilesystem();
        $config = makeMediaConfig();
        $repository = makeRepository();
        $tmpPath = createJpegTempFile();

        // Caller supplies wrong mimeType — but file content is JPEG
        $file = new UploadedFile(
            name: 'photo.jpg',
            tmpPath: $tmpPath,
            mimeType: 'image/png',
            size: 1024,
            extension: 'jpg',
        );

        $manager = new MediaManager(
            filesystemManager: makeFilesystemManager(['public' => $filesystem]),
            config: $config,
            repository: $repository,
            clock: new FakeClock(),
            uploadedFileChecker: makeUploadedFileChecker(),
        );

        $media = $manager->upload($file);

        // The persisted MIME should reflect the content-derived type, not the caller-supplied one
        expect($media->mimeType)->toBe('image/jpeg');

        @unlink($tmpPath);
    },
);

it('rejects an upload loudly when the content-derived MIME type is not in the allowed list', function (): void {
    $filesystem = makeFilesystem();
    $config = makeMediaConfig(allowedMimeTypes: ['image/png', 'image/gif']);
    $repository = makeRepository();
    $tmpPath = createJpegTempFile();

    // Content is JPEG — finfo will derive image/jpeg, which is not in the allowlist
    $file = new UploadedFile(
        name: 'photo.jpg',
        tmpPath: $tmpPath,
        mimeType: 'image/png',
        size: 1024,
        extension: 'jpg',
    );

    $manager = new MediaManager(
        filesystemManager: makeFilesystemManager(['public' => $filesystem]),
        config: $config,
        repository: $repository,
        clock: new FakeClock(),
        uploadedFileChecker: makeUploadedFileChecker(),
    );

    expect(fn () => $manager->upload($file))
        ->toThrow(UploadException::class, 'image/jpeg');

    @unlink($tmpPath);
});

it(
    'rejects an upload loudly when the content-derived MIME type does not match the declared file extension',
    function (): void {
        $filesystem = makeFilesystem();
        $config = makeMediaConfig();
        $repository = makeRepository();
        $tmpPath = createJpegTempFile();

        // Content is JPEG (image/jpeg), but extension declares it as PNG
        $file = new UploadedFile(
            name: 'photo.png',
            tmpPath: $tmpPath,
            mimeType: 'image/jpeg',
            size: 1024,
            extension: 'png',
        );

        $manager = new MediaManager(
            filesystemManager: makeFilesystemManager(['public' => $filesystem]),
            config: $config,
            repository: $repository,
            clock: new FakeClock(),
            uploadedFileChecker: makeUploadedFileChecker(),
        );

        expect(fn () => $manager->upload($file))
            ->toThrow(UploadException::class, 'png');

        @unlink($tmpPath);
    },
);

it('accepts an upload whose content-derived MIME type is in the allowed list', function (): void {
    $filesystem = makeFilesystem();
    $config = makeMediaConfig();
    $repository = makeRepository();
    $tmpPath = createJpegTempFile();

    $file = new UploadedFile(
        name: 'photo.jpg',
        tmpPath: $tmpPath,
        mimeType: 'image/jpeg',
        size: 1024,
        extension: 'jpg',
    );

    $manager = new MediaManager(
        filesystemManager: makeFilesystemManager(['public' => $filesystem]),
        config: $config,
        repository: $repository,
        clock: new FakeClock(),
        uploadedFileChecker: makeUploadedFileChecker(),
    );

    $media = $manager->upload($file);

    expect($media)->toBeInstanceOf(Media::class)
        ->and($media->mimeType)->toBe('image/jpeg');

    @unlink($tmpPath);
});

it('stores uploads under the year and month of the injected clock', function (): void {
    $filesystem = makeFilesystem();
    $tmpPath = createJpegTempFile();

    $file = new UploadedFile(
        name: 'photo.jpg',
        tmpPath: $tmpPath,
        mimeType: 'image/jpeg',
        size: 1024,
        extension: 'jpg',
    );

    $manager = new MediaManager(
        filesystemManager: makeFilesystemManager(['public' => $filesystem]),
        config: makeMediaConfig(),
        repository: makeRepository(),
        clock: new FakeClock('2031-02-28 23:59:59'),
        uploadedFileChecker: makeUploadedFileChecker(),
    );

    $media = $manager->upload($file);

    expect($media->path)->toStartWith('2031/02/')
        ->and($filesystem->exists($media->path))->toBeTrue();

    @unlink($tmpPath);
});

it('writes the upload to the configured media disk, not the default filesystem disk', function (): void {
    $defaultDisk = makeFilesystem();
    $publicDisk = makeFilesystem();
    $filesystemManager = makeFilesystemManager(['local' => $defaultDisk, 'public' => $publicDisk]);

    $manager = new MediaManager(
        filesystemManager: $filesystemManager,
        config: makeMediaConfig(disk: 'public'),
        repository: makeRepository(),
        clock: new FakeClock(),
        uploadedFileChecker: makeUploadedFileChecker(),
    );

    $media = $manager->upload(makeUploadedFile());

    expect($media->disk)->toBe('public')
        ->and($publicDisk->written)->toHaveKey($media->path)
        ->and($defaultDisk->written)->toBeEmpty()
        ->and($filesystemManager->requested)->toBe(['public']);
});

it('reads, checks and deletes media on the disk recorded on the entity', function (): void {
    $oldDisk = makeFilesystem();
    $oldDisk->write('2024/01/old.jpg', 'old-bytes');

    $manager = new MediaManager(
        filesystemManager: makeFilesystemManager(['local' => $oldDisk, 'public' => makeFilesystem()]),
        config: makeMediaConfig(disk: 'public'),
        repository: makeRepository(),
        clock: new FakeClock(),
        uploadedFileChecker: makeUploadedFileChecker(),
    );

    $media = new Media();
    $media->id = 7;
    $media->disk = 'local';
    $media->path = '2024/01/old.jpg';

    expect($manager->retrieve($media))->toBe('old-bytes')
        ->and($manager->exists($media))->toBeTrue();

    $manager->delete($media);

    expect($oldDisk->deleted)->toBe(['2024/01/old.jpg']);
});

it('rejects a tmpPath the uploaded file checker does not trust before storing anything', function (): void {
    $filesystem = makeFilesystem();
    $repository = makeRepository();
    $tmpPath = createJpegTempFile();

    $manager = new MediaManager(
        filesystemManager: makeFilesystemManager(['public' => $filesystem]),
        config: makeMediaConfig(),
        repository: $repository,
        clock: new FakeClock(),
        uploadedFileChecker: makeUploadedFileChecker(trusted: false),
    );

    expect(fn () => $manager->upload(makeUploadedFile(tmpPath: $tmpPath)))
        ->toThrow(UploadException::class, 'not received through PHP upload handling')
        ->and($filesystem->written)->toBeEmpty()
        ->and($repository->saved)->toBeEmpty();

    @unlink($tmpPath);
});

it('throws the media FileNotFoundException when the stored file is gone', function (): void {
    $filesystemException = FilesystemFileNotFoundException::forPath('2024/01/gone.jpg');
    $disk = $this->createStub(FilesystemInterface::class);
    $disk->method('read')->willThrowException($filesystemException);

    $manager = new MediaManager(
        filesystemManager: makeFilesystemManager(['public' => $disk]),
        config: makeMediaConfig(),
        repository: makeRepository(),
        clock: new FakeClock(),
        uploadedFileChecker: makeUploadedFileChecker(),
    );

    $media = new Media();
    $media->disk = 'public';
    $media->path = '2024/01/gone.jpg';

    try {
        $manager->retrieve($media);
        $thrown = null;
    } catch (Throwable $thrown) {
    }

    expect($thrown)->toBeInstanceOf(FileNotFoundException::class)
        ->and($thrown->getMessage())->toContain('2024/01/gone.jpg')->toContain('public')
        ->and($thrown->getPrevious())->toBe($filesystemException);
});

it('accepts an upper-case extension and stores a lower-case one', function (): void {
    $filesystem = makeFilesystem();
    $manager = new MediaManager(
        filesystemManager: makeFilesystemManager(['public' => $filesystem]),
        config: makeMediaConfig(),
        repository: makeRepository(),
        clock: new FakeClock(),
        uploadedFileChecker: makeUploadedFileChecker(),
    );

    $media = $manager->upload(makeUploadedFile(name: 'PHOTO.JPG', extension: 'JPG'));

    expect($media->path)->toEndWith('.jpg')
        ->and($media->filename)->toEndWith('.jpg')
        ->and($filesystem->exists($media->path))->toBeTrue()
        ->and($media->originalFilename)->toBe('PHOTO.JPG');
});
