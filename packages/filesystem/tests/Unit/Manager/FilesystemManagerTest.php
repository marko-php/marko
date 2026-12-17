<?php

declare(strict_types=1);

use Marko\Core\Container\ContainerInterface;
use Marko\Filesystem\Config\FilesystemConfig;
use Marko\Filesystem\Contracts\DiskCapabilityFactoryInterface;
use Marko\Filesystem\Contracts\FilesystemDriverFactoryInterface;
use Marko\Filesystem\Contracts\FilesystemInterface;
use Marko\Filesystem\Contracts\FilesystemManagerInterface;
use Marko\Filesystem\Contracts\RangedReadInterface;
use Marko\Filesystem\Contracts\TemporaryUrlInterface;
use Marko\Filesystem\DefaultFilesystem;
use Marko\Filesystem\Discovery\DriverRegistry;
use Marko\Filesystem\Exceptions\FilesystemException;
use Marko\Filesystem\Exceptions\UnsupportedFilesystemFeatureException;
use Marko\Filesystem\Manager\FilesystemManager;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;
use Marko\Testing\Fake\FakeFilesystem;
use Time\Duration;

function filesystemManagerUnderTest(
    ?FilesystemDriverFactoryInterface $driverFactory = null,
): FilesystemManager {
    $config = new FilesystemConfig(new FakeConfigRepository([
        'filesystem.default' => 'local',
        'filesystem.disks' => [
            'local' => ['driver' => 'memory'],
            's3' => ['driver' => 'memory'],
        ],
    ]));

    $registry = new readonly class () extends DriverRegistry
    {
        public function __construct() {}

        public function get(
            string $name,
        ): string {
            return FilesystemDriverFactoryInterface::class;
        }
    };

    $driverFactory ??= new class () implements FilesystemDriverFactoryInterface
    {
        public function create(
            array $config,
        ): FilesystemInterface {
            return new FakeFilesystem(clock: new FakeClock(), public: false);
        }
    };

    $container = new readonly class ($driverFactory) implements ContainerInterface
    {
        public function __construct(
            private FilesystemDriverFactoryInterface $driverFactory,
        ) {}

        public function get(
            string $id,
        ): FilesystemDriverFactoryInterface {
            return $this->driverFactory;
        }

        public function has(
            string $id,
        ): bool {
            return true;
        }

        public function bind(
            string $interface,
            string|Closure $implementation,
        ): void {}

        public function singleton(
            string $id,
        ): void {}

        public function instance(
            string $id,
            object $instance,
        ): void {}

        public function call(
            Closure $callable,
            array $arguments = [],
        ): mixed {
            return $callable(...$arguments);
        }

        public function resolvedInstances(
            ?string $interface = null,
        ): array {
            return [];
        }
    };

    return new FilesystemManager($config, $registry, $container);
}

it('implements FilesystemManagerInterface', function (): void {
    expect(filesystemManagerUnderTest())->toBeInstanceOf(FilesystemManagerInterface::class);
});

it('binds FilesystemManagerInterface to FilesystemManager and keeps the concrete binding', function (): void {
    $module = require dirname(__DIR__, 3) . '/module.php';

    expect($module['bindings'][FilesystemManagerInterface::class])->toBe(FilesystemManager::class)
        ->and($module['bindings'][FilesystemInterface::class])->toBe(DefaultFilesystem::class);
});

it('caches each disk under its name', function (): void {
    $manager = filesystemManagerUnderTest();

    expect($manager->disk('s3'))->toBe($manager->disk('s3'))
        ->and($manager->disk('s3'))->not->toBe($manager->disk('local'));
});

it('caches the default disk under its real name', function (): void {
    $manager = filesystemManagerUnderTest();

    expect($manager->disk())->toBe($manager->disk('local'));
});

it('replaces a named disk with useDisk and leaves the other disks alone', function (): void {
    $manager = filesystemManagerUnderTest();
    $replacement = new FakeFilesystem(clock: new FakeClock(), public: true);
    $local = $manager->disk('local');

    $manager->useDisk('s3', $replacement);

    expect($manager->disk('s3'))->toBe($replacement)
        ->and($manager->disk('local'))->toBe($local);
});

it('replaces a disk that was already resolved', function (): void {
    $manager = filesystemManagerUnderTest();
    $original = $manager->disk('s3');
    $replacement = new FakeFilesystem(clock: new FakeClock(), public: true);

    $manager->useDisk('s3', $replacement);

    expect($manager->disk('s3'))->toBe($replacement)
        ->and($manager->disk('s3'))->not->toBe($original);
});

it('replaces the default disk entry when useDisk receives null', function (): void {
    $manager = filesystemManagerUnderTest();
    $replacement = new FakeFilesystem(clock: new FakeClock(), public: true);

    $manager->useDisk(null, $replacement);

    expect($manager->disk())->toBe($replacement)
        ->and($manager->disk('local'))->toBe($replacement);
});

it('replaces the default disk when useDisk receives the default disk name', function (): void {
    $manager = filesystemManagerUnderTest();
    $replacement = new FakeFilesystem(clock: new FakeClock(), public: true);

    $manager->useDisk('local', $replacement);

    expect($manager->disk())->toBe($replacement);
});

it('routes DefaultFilesystem through a replaced default disk', function (): void {
    $manager = filesystemManagerUnderTest();
    $replacement = new FakeFilesystem(clock: new FakeClock(), public: true);
    $manager->useDisk(null, $replacement);

    new DefaultFilesystem($manager)->write('avatars/1.png', 'png-bytes');

    expect($replacement->read('avatars/1.png'))->toBe('png-bytes');
});

function rangedFakeFilesystem(): FakeFilesystem
{
    return new class (clock: new FakeClock(), public: false) extends FakeFilesystem implements RangedReadInterface
    {
        public function readRange(
            string $path,
            int $offset,
            ?int $length = null,
        ): iterable {
            return [];
        }
    };
}

it('returns the disk itself when the disk has the capability', function (): void {
    $disk = rangedFakeFilesystem();
    $manager = filesystemManagerUnderTest(new readonly class ($disk) implements FilesystemDriverFactoryInterface
    {
        public function __construct(
            private FilesystemInterface $disk,
        ) {}

        public function create(
            array $config,
        ): FilesystemInterface {
            return $this->disk;
        }
    });

    expect($manager->capability(RangedReadInterface::class, 's3'))->toBe($disk);
});

class RecordingCapabilityFactory implements FilesystemDriverFactoryInterface, DiskCapabilityFactoryInterface
{
    /** @var array<int, array{string, string, FilesystemInterface, array<string, mixed>}> */
    public array $calls = [];

    public ?FilesystemInterface $disk = null;

    public function __construct(
        private readonly ?object $capabilityObject,
    ) {}

    public function create(
        array $config,
    ): FilesystemInterface {
        return $this->disk = new FakeFilesystem(clock: new FakeClock(), public: false);
    }

    public function createCapability(
        string $capability,
        string $diskName,
        FilesystemInterface $disk,
        array $config,
    ): ?object {
        $this->calls[] = [$capability, $diskName, $disk, $config];

        return $this->capabilityObject;
    }
}

function stubTemporaryUrls(): TemporaryUrlInterface
{
    return new class () implements TemporaryUrlInterface
    {
        public function temporaryUrl(
            string $path,
            Duration $expiration,
        ): string {
            return 'https://example.test/' . $path;
        }
    };
}

it('returns the object the driver factory builds for the capability', function (): void {
    $urls = stubTemporaryUrls();
    $factory = new RecordingCapabilityFactory($urls);
    $manager = filesystemManagerUnderTest($factory);

    $first = $manager->capability(TemporaryUrlInterface::class, 's3');
    $second = $manager->capability(TemporaryUrlInterface::class, 's3');

    expect($first)->toBe($urls)
        ->and($second)->toBe($first)
        ->and($factory->calls)->toHaveCount(1)
        ->and($factory->calls[0][0])->toBe(TemporaryUrlInterface::class)
        ->and($factory->calls[0][1])->toBe('s3')
        ->and($factory->calls[0][2])->toBe($factory->disk)
        ->and($factory->calls[0][3])->toBe(['driver' => 'memory']);
});

it('throws naming the disk and the interface when neither has the capability', function (): void {
    $manager = filesystemManagerUnderTest();

    try {
        $manager->capability(TemporaryUrlInterface::class, 's3');
        $this->fail('Expected UnsupportedFilesystemFeatureException');
    } catch (UnsupportedFilesystemFeatureException $exception) {
        expect($exception->getMessage())->toContain("'s3'")
            ->toContain(TemporaryUrlInterface::class)
            ->and($exception->getFeature())->toBe(TemporaryUrlInterface::class)
            ->and($exception->getDriver())->toBe('memory');
    }
});

it('asks the default disk when no disk is named', function (): void {
    $urls = stubTemporaryUrls();
    $factory = new RecordingCapabilityFactory($urls);
    $manager = filesystemManagerUnderTest($factory);

    expect($manager->capability(TemporaryUrlInterface::class))->toBe($urls)
        ->and($manager->capability(TemporaryUrlInterface::class, 'local'))->toBe($urls)
        ->and($factory->calls)->toHaveCount(1)
        ->and($factory->calls[0][1])->toBe('local')
        ->and($factory->calls[0][2])->toBe($manager->disk());
});

it('does not ask the driver factory for a replaced disk', function (): void {
    $urls = stubTemporaryUrls();
    $factory = new RecordingCapabilityFactory($urls);
    $manager = filesystemManagerUnderTest($factory);
    $replacement = new FakeFilesystem(clock: new FakeClock(), public: true);

    $manager->useDisk('s3', $replacement);

    expect(fn () => $manager->capability(TemporaryUrlInterface::class, 's3'))
        ->toThrow(UnsupportedFilesystemFeatureException::class)
        ->and($factory->calls)->toBeEmpty();
});

it('does not hand out a capability after its disk was replaced', function (): void {
    $urls = stubTemporaryUrls();
    $manager = filesystemManagerUnderTest(new RecordingCapabilityFactory($urls));
    $manager->capability(TemporaryUrlInterface::class, 's3');

    $manager->useDisk('s3', new FakeFilesystem(clock: new FakeClock(), public: true));

    try {
        $manager->capability(TemporaryUrlInterface::class, 's3');
        $this->fail('Expected UnsupportedFilesystemFeatureException');
    } catch (UnsupportedFilesystemFeatureException $exception) {
        expect($exception->getMessage())->toContain("'s3'")
            ->and($exception->getDriver())->toBe(FakeFilesystem::class);
    }
});

it('throws when the driver factory returns an object without the capability', function (): void {
    $factory = new RecordingCapabilityFactory(new stdClass());
    $manager = filesystemManagerUnderTest($factory);

    try {
        $manager->capability(TemporaryUrlInterface::class, 's3');
        $this->fail('Expected FilesystemException');
    } catch (FilesystemException $exception) {
        expect($exception)->not->toBeInstanceOf(UnsupportedFilesystemFeatureException::class)
            ->and($exception->getMessage())->toContain($factory::class)
            ->toContain(TemporaryUrlInterface::class);
    }
});

/**
 * A disk that builds its own capability objects and records what it was asked for.
 */
class CapabilityBuildingDisk extends FakeFilesystem implements DiskCapabilityFactoryInterface
{
    /** @var array<int, array{string, string, FilesystemInterface, array<string, mixed>}> */
    public array $calls = [];

    public function __construct(
        private readonly ?object $capabilityObject,
    ) {
        parent::__construct(clock: new FakeClock(), public: false);
    }

    public function createCapability(
        string $capability,
        string $diskName,
        FilesystemInterface $disk,
        array $config,
    ): ?object {
        $this->calls[] = [$capability, $diskName, $disk, $config];

        return $this->capabilityObject;
    }
}

it('returns the capability a replaced disk builds itself', function (): void {
    $urls = stubTemporaryUrls();
    $disk = new CapabilityBuildingDisk($urls);
    $manager = filesystemManagerUnderTest();
    $manager->useDisk('unconfigured', $disk);

    $first = $manager->capability(TemporaryUrlInterface::class, 'unconfigured');
    $second = $manager->capability(TemporaryUrlInterface::class, 'unconfigured');

    expect($first)->toBe($urls)
        ->and($second)->toBe($urls)
        ->and($disk->calls)->toHaveCount(1)
        ->and($disk->calls[0][0])->toBe(TemporaryUrlInterface::class)
        ->and($disk->calls[0][1])->toBe('unconfigured')
        ->and($disk->calls[0][2])->toBe($disk)
        ->and($disk->calls[0][3])->toBeEmpty();
});

it('asks the new disk after a disk with a built capability is replaced', function (): void {
    $oldUrls = stubTemporaryUrls();
    $newUrls = stubTemporaryUrls();
    $manager = filesystemManagerUnderTest();
    $manager->useDisk('s3', new CapabilityBuildingDisk($oldUrls));
    $manager->capability(TemporaryUrlInterface::class, 's3');

    $manager->useDisk('s3', new CapabilityBuildingDisk($newUrls));

    expect($manager->capability(TemporaryUrlInterface::class, 's3'))->toBe($newUrls);
});

it('asks no driver factory for a replaced disk that builds no capabilities', function (): void {
    $factory = new RecordingCapabilityFactory(stubTemporaryUrls());
    $manager = filesystemManagerUnderTest($factory);
    $disk = new DefaultFilesystem($manager);

    $manager->useDisk('s3', $disk);

    try {
        $manager->capability(TemporaryUrlInterface::class, 's3');
        $this->fail('Expected UnsupportedFilesystemFeatureException');
    } catch (UnsupportedFilesystemFeatureException $exception) {
        expect($exception->getFeature())->toBe(TemporaryUrlInterface::class)
            ->and($exception->getDriver())->toBe(DefaultFilesystem::class)
            ->and($factory->calls)->toBeEmpty();
    }
});

it('forwards a ranged read of the default filesystem to the default disk', function (): void {
    $disk = new FakeFilesystem(clock: new FakeClock(), public: false, capabilities: [RangedReadInterface::class]);
    $disk->write('media/clip.bin', '0123456789abcdefghij');
    $manager = filesystemManagerUnderTest();
    $manager->useDisk(null, $disk);
    $filesystem = new DefaultFilesystem($manager);

    expect($filesystem)->toBeInstanceOf(RangedReadInterface::class);

    $chunks = [...$filesystem->readRange('media/clip.bin', 10, 5)];

    expect(implode('', $chunks))->toBe('abcde');
});
