<?php

declare(strict_types=1);

use Marko\Core\Container\Container;
use Marko\Filesystem\Config\FilesystemConfig;
use Marko\Filesystem\Contracts\DirectUploadInterface;
use Marko\Filesystem\Contracts\FilesystemInterface;
use Marko\Filesystem\Contracts\RangedReadInterface;
use Marko\Filesystem\Contracts\TemporaryUrlInterface;
use Marko\Filesystem\Discovery\DriverRegistry;
use Marko\Filesystem\Exceptions\FilesystemException;
use Marko\Filesystem\Exceptions\PathException;
use Marko\Filesystem\Exceptions\UnsupportedFilesystemFeatureException;
use Marko\Filesystem\Exceptions\UploadException;
use Marko\Filesystem\Exceptions\UploadNotFoundException;
use Marko\Filesystem\Manager\FilesystemManager;
use Marko\Filesystem\Tests\Support\RangedReadContract;
use Marko\Filesystem\Values\UploadSession;
use Marko\Testing\Exceptions\AssertionFailedException;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;
use Marko\Testing\Fake\FakeFilesystem;
use Time\Duration;

function fakeFilesystem(): FakeFilesystem
{
    return new FakeFilesystem(clock: new FakeClock('2026-10-31 12:00:00'), public: false);
}

/**
 * A real manager with the fake in place as its default disk. The fake needs neither the driver
 * registry nor the container.
 */
function managerWithFakeDisk(
    FakeFilesystem $disk,
): FilesystemManager {
    $config = new FilesystemConfig(new FakeConfigRepository([
        'filesystem.default' => 'fake',
        'filesystem.disks' => ['fake' => ['driver' => 'fake']],
    ]));
    /** @noinspection PhpMissingParentConstructorInspection - Test stub intentionally skips parent */
    $registry = new readonly class () extends DriverRegistry
    {
        /** @noinspection PhpMissingParentConstructorInspection */
        public function __construct() {}
    };
    $manager = new FilesystemManager($config, $registry, new Container());
    $manager->useDisk(null, $disk);

    return $manager;
}

RangedReadContract::register(
    diskName: 'Fake',
    makeDisk: function (string $path, string $contents): RangedReadInterface {
        $disk = new FakeFilesystem(
            clock: new FakeClock('2026-10-31 12:00:00'),
            public: false,
            capabilities: [RangedReadInterface::class],
        );
        $disk->write($path, $contents);

        return managerWithFakeDisk($disk)->capability(RangedReadInterface::class);
    },
);

it('implements FilesystemInterface', function (): void {
    expect(fakeFilesystem())->toBeInstanceOf(FilesystemInterface::class);
});

it('takes lastModified from the injected clock', function (): void {
    $clock = new FakeClock('2026-10-31 12:00:00');
    $filesystem = new FakeFilesystem(clock: $clock, public: false);

    $filesystem->write('a.txt', 'a');
    $clock->travel('+1 hour');
    $filesystem->write('b.txt', 'b');

    expect($filesystem->lastModified('a.txt'))->toBe(new DateTimeImmutable('2026-10-31 12:00:00')->getTimestamp())
        ->and($filesystem->lastModified('b.txt'))->toBe(new DateTimeImmutable('2026-10-31 13:00:00')->getTimestamp())
        ->and($filesystem->info('b.txt')->lastModified)->toBe($filesystem->lastModified('b.txt'));
});

it('rejects backslashes, the strictest driver rule, so tests catch paths S3 would refuse', function (): void {
    expect(fn () => fakeFilesystem()->write('docs\\a.txt', 'x'))
        ->toThrow(PathException::class, 'Invalid path');
});

it('refuses to write a file over a directory', function (): void {
    $filesystem = fakeFilesystem();
    $filesystem->makeDirectory('docs');

    expect(fn () => $filesystem->write('docs', 'x'))
        ->toThrow(FilesystemException::class, "Cannot write to 'docs'");
});

it('refuses to create a file or directory beneath a file', function (): void {
    $filesystem = fakeFilesystem();
    $filesystem->write('a.txt', 'x');

    expect(fn () => $filesystem->write('a.txt/b.txt', 'x'))
        ->toThrow(FilesystemException::class, "'a.txt' is a file")
        ->and(fn () => $filesystem->makeDirectory('a.txt/sub'))
        ->toThrow(FilesystemException::class, "'a.txt' is a file");
});

it('moves a directory with everything in it', function (): void {
    $filesystem = fakeFilesystem();
    $filesystem->write('docs/a.txt', 'a');
    $filesystem->write('docs/nested/b.txt', 'b');

    $filesystem->move('docs', 'archive/docs');

    expect($filesystem->read('archive/docs/a.txt'))->toBe('a')
        ->and($filesystem->read('archive/docs/nested/b.txt'))->toBe('b')
        ->and($filesystem->exists('docs'))->toBeFalse();
});

it('passes assertExists for a file or directory and fails for a missing path', function (): void {
    $filesystem = fakeFilesystem();
    $filesystem->write('avatars/1.png', 'png');

    $filesystem->assertExists('avatars/1.png');
    $filesystem->assertExists('/avatars');

    expect(fn () => $filesystem->assertExists('avatars/2.png'))
        ->toThrow(AssertionFailedException::class, "Expected 'avatars/2.png' to exist on the fake filesystem");
});

it('passes assertMissing for a missing path and fails for an existing one', function (): void {
    $filesystem = fakeFilesystem();
    $filesystem->write('avatars/1.png', 'png');

    $filesystem->assertMissing('avatars/2.png');

    expect(fn () => $filesystem->assertMissing('avatars/1.png'))
        ->toThrow(AssertionFailedException::class, "Expected 'avatars/1.png' to be missing");
});

it('passes assertContent for matching contents and fails otherwise', function (): void {
    $filesystem = fakeFilesystem();
    $filesystem->write('a.txt', 'expected');

    $filesystem->assertContent('a.txt', 'expected');

    expect(fn () => $filesystem->assertContent('a.txt', 'other'))
        ->toThrow(AssertionFailedException::class, "Expected 'a.txt' to contain")
        ->and(fn () => $filesystem->assertContent('missing.txt', 'x'))
        ->toThrow(AssertionFailedException::class, "Expected 'missing.txt' to exist");
});

it('passes assertDirectoryEmpty for an empty directory and fails otherwise', function (): void {
    $filesystem = fakeFilesystem();
    $filesystem->makeDirectory('empty');
    $filesystem->write('full/a.txt', 'a');

    $filesystem->assertDirectoryEmpty('empty');

    expect(fn () => $filesystem->assertDirectoryEmpty('full'))
        ->toThrow(AssertionFailedException::class, "Expected directory 'full' to be empty but it contains: full/a.txt")
        ->and(fn () => $filesystem->assertDirectoryEmpty('missing'))
        ->toThrow(AssertionFailedException::class, "Expected directory 'missing' to exist");
});

it('counts every call that stores contents for assertWrittenCount', function (): void {
    $filesystem = fakeFilesystem();
    $stream = fopen('php://memory', 'r+b');
    fwrite($stream, 's');
    rewind($stream);

    $filesystem->write('a.txt', 'a');
    $filesystem->writeStream('b.txt', $stream);
    $filesystem->append('c.txt', 'c');
    $filesystem->copy('a.txt', 'd.txt');
    $filesystem->move('d.txt', 'e.txt');
    fclose($stream);

    $filesystem->assertWrittenCount(5);

    expect($filesystem->written)->toBe(['a.txt', 'b.txt', 'c.txt', 'd.txt', 'e.txt'])
        ->and(fn () => $filesystem->assertWrittenCount(1))
        ->toThrow(AssertionFailedException::class, 'Expected 1 files written but got 5.');
});

it('does not count reads, deletes or directory changes as writes', function (): void {
    $filesystem = fakeFilesystem();
    $filesystem->write('a.txt', 'a');

    $filesystem->read('a.txt');
    $filesystem->makeDirectory('docs');
    $filesystem->setVisibility('a.txt', 'public');
    $filesystem->delete('a.txt');
    $filesystem->deleteDirectory('docs');

    expect($filesystem->written)->toBe(['a.txt']);
});

it('clears every file, directory and recorded write', function (): void {
    $filesystem = fakeFilesystem();
    $filesystem->write('docs/a.txt', 'a');
    $filesystem->makeDirectory('empty');

    $filesystem->clear();

    expect($filesystem->exists('docs'))->toBeFalse()
        ->and($filesystem->exists('empty'))->toBeFalse()
        ->and($filesystem->written)->toBe([])
        ->and($filesystem->listDirectory('/')->entries())->toBe([]);
});

it('normalizes paths given to assertions', function (): void {
    $filesystem = fakeFilesystem();
    $filesystem->write('docs/a.txt', 'a');

    $filesystem->assertExists('/docs//a.txt');
    $filesystem->assertContent('./docs/a.txt', 'a');

    expect(fn () => $filesystem->assertExists('../docs/a.txt'))->toThrow(PathException::class);
});

function fakeDiskTemporaryUrls(): TemporaryUrlInterface
{
    $disk = new FakeFilesystem(
        clock: new FakeClock('2026-10-31 12:00:00'),
        public: false,
        capabilities: [TemporaryUrlInterface::class],
    );

    return managerWithFakeDisk($disk)->capability(TemporaryUrlInterface::class);
}

it('hands out a predictable temporary URL', function (): void {
    $urls = fakeDiskTemporaryUrls();
    $expires = new DateTimeImmutable('2026-10-31 12:00:00')->getTimestamp() + 600;

    expect($urls->temporaryUrl('/docs//my report.pdf', Duration::fromMinutes(10)))
        ->toBe("https://fake-disk.test/docs/my%20report.pdf?expires=$expires");
});

it('rejects a temporary URL expiration outside 1 second to 7 days', function (): void {
    $urls = fakeDiskTemporaryUrls();
    $now = new DateTimeImmutable('2026-10-31 12:00:00')->getTimestamp();

    expect($urls->temporaryUrl('a.txt', Duration::fromSeconds(1)))
        ->toBe('https://fake-disk.test/a.txt?expires=' . ($now + 1))
        ->and($urls->temporaryUrl('a.txt', Duration::fromSeconds(604800)))
        ->toBe('https://fake-disk.test/a.txt?expires=' . ($now + 604800))
        ->and(fn () => $urls->temporaryUrl('a.txt', Duration::fromSeconds(0)))
        ->toThrow(FilesystemException::class, 'Invalid temporary URL expiration: 0 seconds')
        ->and(fn () => $urls->temporaryUrl('a.txt', Duration::fromMilliseconds(999)))
        ->toThrow(FilesystemException::class, 'Invalid temporary URL expiration: 0.999 seconds')
        ->and(fn () => $urls->temporaryUrl('a.txt', Duration::fromSeconds(604801)))
        ->toThrow(FilesystemException::class, 'Invalid temporary URL expiration: 604801 seconds');
});

it('rejects a temporary URL for the disk root', function (): void {
    $urls = fakeDiskTemporaryUrls();

    expect(fn () => $urls->temporaryUrl('', Duration::fromMinutes(10)))
        ->toThrow(PathException::class, 'Invalid path')
        ->and(fn () => $urls->temporaryUrl('/', Duration::fromMinutes(10)))
        ->toThrow(PathException::class, 'Invalid path');
});

it('rejects a capability it has no fake for', function (): void {
    expect(fn () => new FakeFilesystem(
        clock: new FakeClock('2026-10-31 12:00:00'),
        public: false,
        capabilities: [FilesystemInterface::class],
    ))->toThrow(FilesystemException::class, FilesystemInterface::class)
        ->and(fn () => new FakeFilesystem(
            clock: new FakeClock('2026-10-31 12:00:00'),
            public: false,
            capabilities: [FilesystemInterface::class],
        ))->toThrow(FilesystemException::class, RangedReadInterface::class);
});

it('throws the standard exception for a capability that was not enabled', function (string $capability): void {
    $manager = managerWithFakeDisk(fakeFilesystem());

    try {
        $manager->capability($capability);
        $this->fail('Expected UnsupportedFilesystemFeatureException');
    } catch (UnsupportedFilesystemFeatureException $exception) {
        expect($exception->getFeature())->toBe($capability);
    }
})->with([
    'ranged reads' => [RangedReadInterface::class],
    'temporary URLs' => [TemporaryUrlInterface::class],
    'direct uploads' => [DirectUploadInterface::class],
]);

it('is never a capability contract itself, with or without them enabled', function (): void {
    $enabled = new FakeFilesystem(
        clock: new FakeClock('2026-10-31 12:00:00'),
        public: false,
        capabilities: [RangedReadInterface::class, TemporaryUrlInterface::class, DirectUploadInterface::class],
    );

    expect(fakeFilesystem())
        ->not->toBeInstanceOf(RangedReadInterface::class)
        ->not->toBeInstanceOf(TemporaryUrlInterface::class)
        ->not->toBeInstanceOf(DirectUploadInterface::class)
        ->and($enabled)
        ->not->toBeInstanceOf(RangedReadInterface::class)
        ->not->toBeInstanceOf(TemporaryUrlInterface::class)
        ->not->toBeInstanceOf(DirectUploadInterface::class);
});

function fakeDiskWithUploads(
    ?FakeClock $clock = null,
): FakeFilesystem {
    return new FakeFilesystem(
        clock: $clock ?? new FakeClock('2026-10-31 12:00:00'),
        public: false,
        capabilities: [DirectUploadInterface::class],
    );
}

it('stores the file once every part was received and the upload is completed', function (): void {
    $disk = fakeDiskWithUploads();
    $uploads = managerWithFakeDisk($disk)->capability(DirectUploadInterface::class);
    $session = $uploads->beginUpload('videos/clip.mp4', 10, 4);
    $urls = [];

    foreach ([1, 2, 3] as $partNumber) {
        $urls[$partNumber] = $uploads->partUrl($session, $partNumber, Duration::fromMinutes(10));
    }

    $disk->receivePart($urls[3], 'ij');
    $disk->receivePart($urls[1], 'abcd');
    $disk->receivePart($urls[2], 'efgh');
    $info = $uploads->completeUpload($session);

    expect($disk->read('videos/clip.mp4'))->toBe('abcdefghij')
        ->and($info->size)->toBe(10)
        ->and($info->path)->toBe('videos/clip.mp4')
        ->and($disk->written)->toBe(['videos/clip.mp4']);
});

it('keeps the upload open when a part is missing or has the wrong length', function (): void {
    $disk = fakeDiskWithUploads();
    $uploads = managerWithFakeDisk($disk)->capability(DirectUploadInterface::class);
    $session = $uploads->beginUpload('videos/clip.mp4', 6, 4);
    $first = $uploads->partUrl($session, 1, Duration::fromMinutes(10));
    $second = $uploads->partUrl($session, 2, Duration::fromMinutes(10));

    $disk->receivePart($first, 'abcd');

    expect(fn () => $uploads->completeUpload($session))
        ->toThrow(UploadException::class, 'parts missing: 2');

    $disk->receivePart($second, 'efg');

    expect(fn () => $uploads->completeUpload($session))
        ->toThrow(UploadException::class, 'part 2 has 3 bytes, expected 2')
        ->and($disk->exists('videos/clip.mp4'))->toBeFalse();

    $disk->receivePart($second, 'ef');

    expect($uploads->completeUpload($session)->size)->toBe(6)
        ->and($disk->read('videos/clip.mp4'))->toBe('abcdef');
});

it('rejects an upload path that is the disk root or ends in a slash', function (): void {
    $uploads = managerWithFakeDisk(fakeDiskWithUploads())->capability(DirectUploadInterface::class);

    expect(fn () => $uploads->beginUpload('', 6, 4))
        ->toThrow(PathException::class, 'Invalid path')
        ->and(fn () => $uploads->beginUpload('/', 6, 4))
        ->toThrow(PathException::class, 'Invalid path')
        ->and(fn () => $uploads->beginUpload('videos/', 6, 4))
        ->toThrow(PathException::class, "Invalid path: 'videos/'");
});

it('rejects a session that differs from the one that began the upload', function (): void {
    $uploads = managerWithFakeDisk(fakeDiskWithUploads())->capability(DirectUploadInterface::class);
    $session = $uploads->beginUpload('videos/clip.mp4', 6, 4);
    $forged = [
        new UploadSession('videos/other.mp4', $session->id, 6, 4),
        new UploadSession('videos/clip.mp4', $session->id, 7, 4),
        new UploadSession('videos/clip.mp4', $session->id, 6, 3),
    ];

    foreach ($forged as $differing) {
        expect(fn () => $uploads->partUrl($differing, 1, Duration::fromMinutes(10)))
            ->toThrow(UploadException::class, 'does not match')
            ->and(fn () => $uploads->completeUpload($differing))
            ->toThrow(UploadException::class, 'does not match');
    }
});

it('no longer knows an upload that was completed or aborted', function (): void {
    $disk = fakeDiskWithUploads();
    $uploads = managerWithFakeDisk($disk)->capability(DirectUploadInterface::class);
    $completed = $uploads->beginUpload('videos/done.mp4', 2, 2);
    $completedUrl = $uploads->partUrl($completed, 1, Duration::fromMinutes(10));
    $disk->receivePart($completedUrl, 'ab');
    $uploads->completeUpload($completed);
    $aborted = $uploads->beginUpload('videos/dropped.mp4', 2, 2);
    $abortedUrl = $uploads->partUrl($aborted, 1, Duration::fromMinutes(10));
    $uploads->abortUpload($aborted);

    foreach ([[$completed, $completedUrl], [$aborted, $abortedUrl]] as [$session, $url]) {
        expect(fn () => $uploads->partUrl($session, 1, Duration::fromMinutes(10)))
            ->toThrow(UploadNotFoundException::class, $session->id)
            ->and(fn () => $disk->receivePart($url, 'ab'))
            ->toThrow(UploadNotFoundException::class, $session->id)
            ->and(fn () => $uploads->completeUpload($session))
            ->toThrow(UploadNotFoundException::class, $session->id);
    }

    $uploads->abortUpload($completed);
    $uploads->abortUpload($aborted);

    expect($disk->read('videos/done.mp4'))->toBe('ab')
        ->and($disk->exists('videos/dropped.mp4'))->toBeFalse();
});

it('rejects a part sent to a URL it did not hand out', function (): void {
    $disk = fakeDiskWithUploads();
    $uploads = managerWithFakeDisk($disk)->capability(DirectUploadInterface::class);
    $session = $uploads->beginUpload('videos/clip.mp4', 6, 4);
    $url = $uploads->partUrl($session, 1, Duration::fromMinutes(10));

    expect(fn () => $disk->receivePart('https://fake-disk.test/uploads/upload-9/1?expires=1', 'abcd'))
        ->toThrow(AssertionFailedException::class, 'upload-9/1')
        ->and(fn () => $disk->receivePart($url . '0', 'abcd'))
        ->toThrow(AssertionFailedException::class, 'did not hand out');
});

it('rejects a part sent to an expired URL', function (): void {
    $clock = new FakeClock('2026-10-31 12:00:00');
    $disk = fakeDiskWithUploads($clock);
    $uploads = managerWithFakeDisk($disk)->capability(DirectUploadInterface::class);
    $session = $uploads->beginUpload('videos/clip.mp4', 4, 4);
    $url = $uploads->partUrl($session, 1, Duration::fromMinutes(10));

    $clock->travel('+599 seconds');
    $disk->receivePart($url, 'abcd');
    $clock->travel('+1 second');

    expect(fn () => $disk->receivePart($url, 'wxyz'))
        ->toThrow(AssertionFailedException::class, 'expired')
        ->and($uploads->completeUpload($session)->size)->toBe(4)
        ->and($disk->read('videos/clip.mp4'))->toBe('abcd');
});

it('fails assertNoPendingUploads while an upload is neither completed nor aborted', function (): void {
    $disk = fakeDiskWithUploads();
    $uploads = managerWithFakeDisk($disk)->capability(DirectUploadInterface::class);
    $completed = $uploads->beginUpload('videos/done.mp4', 2, 2);
    $disk->receivePart($uploads->partUrl($completed, 1, Duration::fromMinutes(10)), 'ab');
    $uploads->completeUpload($completed);
    $aborted = $uploads->beginUpload('videos/dropped.mp4', 2, 2);
    $uploads->abortUpload($aborted);

    $disk->assertNoPendingUploads();

    $pending = $uploads->beginUpload('videos/pending.mp4', 2, 2);
    $other = $uploads->beginUpload('/videos//other.mp4', 2, 2);

    expect(fn () => $disk->assertNoPendingUploads())
        ->toThrow(AssertionFailedException::class, 'videos/pending.mp4, videos/other.mp4');

    $disk->clear();
    $disk->assertNoPendingUploads();

    expect(fn () => $uploads->completeUpload($pending))
        ->toThrow(UploadNotFoundException::class, $pending->id)
        ->and(fn () => $uploads->partUrl($other, 1, Duration::fromMinutes(10)))
        ->toThrow(UploadNotFoundException::class, $other->id)
        ->and($uploads->beginUpload('videos/next.mp4', 2, 2)->id)->toBe('upload-5');
});

it('hands out a predictable part URL and rejects a bad part number or expiration', function (): void {
    $uploads = managerWithFakeDisk(fakeDiskWithUploads())->capability(DirectUploadInterface::class);
    $session = $uploads->beginUpload('videos/clip.mp4', 6, 4);
    $expires = new DateTimeImmutable('2026-10-31 12:00:00')->getTimestamp() + 600;

    expect($session->id)->toBe('upload-1')
        ->and($uploads->partUrl($session, 2, Duration::fromMinutes(10)))
        ->toBe("https://fake-disk.test/uploads/upload-1/2?expires=$expires")
        ->and(fn () => $uploads->partUrl($session, 0, Duration::fromMinutes(10)))
        ->toThrow(UploadException::class, 'Invalid part number 0')
        ->and(fn () => $uploads->partUrl($session, 3, Duration::fromMinutes(10)))
        ->toThrow(UploadException::class, 'Invalid part number 3')
        ->and(fn () => $uploads->partUrl($session, 1, Duration::fromSeconds(0)))
        ->toThrow(FilesystemException::class, 'Invalid temporary URL expiration: 0 seconds')
        ->and(fn () => $uploads->partUrl($session, 1, Duration::fromSeconds(604801)))
        ->toThrow(FilesystemException::class, 'Invalid temporary URL expiration: 604801 seconds')
        ->and($uploads->beginUpload('videos/other.mp4', 6, 4)->id)->toBe('upload-2');
});

it('fails receivePart loudly on a disk without direct uploads', function (): void {
    $disk = fakeFilesystem();

    expect(fn () => $disk->receivePart('https://fake-disk.test/uploads/upload-1/1?expires=1', 'x'))
        ->toThrow(AssertionFailedException::class, 'did not hand out');
});
