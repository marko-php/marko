<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Sqlite\Connection\SqliteConnection;
use Marko\Media\Contracts\AttachmentInterface;
use Marko\Media\Contracts\MediaAttachmentRepositoryInterface;
use Marko\Media\Contracts\MediaManagerInterface;
use Marko\Media\Contracts\MediaRepositoryInterface;
use Marko\Media\Contracts\UrlGeneratorInterface;
use Marko\Media\Entity\Media;
use Marko\Media\Repository\MediaAttachmentRepository;
use Marko\Media\Repository\MediaRepository;
use Marko\Media\Service\AttachmentManager;
use Marko\Media\Service\MediaManager;
use Marko\Media\Service\UrlGenerator;
use Marko\Media\Value\UploadedFile;
use Marko\Testing\Fake\FakeClock;
use PHPUnit\Framework\Assert;
use Psr\Clock\ClockInterface;

const MEDIA_WIRING_PACKAGES = [
    'core',
    'clock',
    'config',
    'database',
    'database-sqlite',
    'filesystem',
    'filesystem-local',
    'validation',
    'media',
];

class RecordingSqliteConnection extends SqliteConnection
{
    /**
     * @var list<string>
     */
    public array $queries = [];

    public function query(
        string $sql,
        array $bindings = [],
    ): array {
        $this->queries[] = $sql;

        return parent::query($sql, $bindings);
    }
}

/**
 * The application and project of the running test, so afterEach can clean up.
 *
 * @return array{app: ?Application, project: ?string}
 */
function &mediaWiringState(): array
{
    static $state = ['app' => null, 'project' => null];

    return $state;
}

/**
 * Boot a temporary project with the real module.php files and no app module,
 * so no binding but the packages' own can answer.
 */
function bootMediaWiring(
    string $timezone = 'UTC',
    bool $recordQueries = false,
): Application {
    $project = createIntegrationProject(MEDIA_WIRING_PACKAGES);
    $state = &mediaWiringState();
    $state['project'] = $project;

    makeIntegrationDirectory("$project/config");
    file_put_contents(
        "$project/config/database.php",
        '<?php return ' . var_export(
            ['driver' => 'sqlite', 'database' => ':memory:', 'timezone' => $timezone],
            true,
        ) . ';',
    );

    $state['app'] = Application::boot($project);

    if ($recordQueries) {
        $state['app']->container->instance(
            ConnectionInterface::class,
            $state['app']->container->make(RecordingSqliteConnection::class),
        );
    }

    return $state['app'];
}

/**
 * Create the media tables from the entities, the way an app does in development.
 */
function migrateMediaWiring(
    Application $app,
): void {
    $result = runIntegrationCommand($app, 'db:migrate', ['--generate', '--no-interaction']);

    Assert::assertSame(0, $result['exitCode'], "db:migrate failed:\n" . $result['output']);
}

/**
 * Upload a real 1x1 PNG named PIC.PNG, with the extension as the browser sent it.
 */
function uploadMediaPic(
    Application $app,
): Media {
    $path = mediaWiringState()['project'] . '/storage/PIC.PNG';
    $bytes = base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==',
    );
    file_put_contents($path, $bytes);

    return $app->container->get(MediaManagerInterface::class)->upload(
        new UploadedFile('PIC.PNG', $path, 'image/png', strlen($bytes), pathinfo('PIC.PNG', PATHINFO_EXTENSION)),
    );
}

/**
 * Store a media row with no file behind it, for tests of the attachments.
 */
function storeMediaRow(
    Application $app,
    string $name,
): Media {
    $media = new Media();
    $media->filename = $name;
    $media->originalFilename = $name;
    $media->mimeType = 'image/png';
    $media->size = 1;
    $media->disk = 'public';
    $media->path = "2031/02/$name";

    return $app->container->get(MediaRepositoryInterface::class)->save($media);
}

afterEach(function (): void {
    $state = &mediaWiringState();
    $state['app']?->shutdown();

    if ($state['project'] !== null) {
        removeIntegrationProject($state['project']);
    }

    $state = ['app' => null, 'project' => null];
});

it(
    'resolves the media manager, url generator and attachment manager from the module\'s own bindings',
    function (): void {
        $app = bootMediaWiring();

        expect($app->container->get(MediaManagerInterface::class))->toBeInstanceOf(MediaManager::class)
            ->and($app->container->get(UrlGeneratorInterface::class))->toBeInstanceOf(UrlGenerator::class)
            ->and($app->container->get(AttachmentInterface::class))->toBeInstanceOf(AttachmentManager::class)
            ->and($app->container->get(MediaRepositoryInterface::class))->toBeInstanceOf(MediaRepository::class)
            ->and($app->container->get(MediaAttachmentRepositoryInterface::class))->toBeInstanceOf(
                MediaAttachmentRepository::class,
            );
    },
);

it('uploads a file and stores its Media row', function (): void {
    $app = bootMediaWiring();
    migrateMediaWiring($app);

    $media = uploadMediaPic($app);
    $found = $app->container->get(MediaRepositoryInterface::class)->find($media->id);
    $rows = $app->container->get(ConnectionInterface::class)->query('SELECT * FROM media');
    $stored = mediaWiringState()['project'] . '/storage/public/' . $media->path;

    expect($media->id)->toBe(1)
        ->and($found)->toBeInstanceOf(Media::class)
        ->and($found->originalFilename)->toBe('PIC.PNG')
        ->and($found->mimeType)->toBe('image/png')
        ->and($found->disk)->toBe('public')
        ->and($found->path)->toBe($media->path)
        ->and($rows)->toHaveCount(1)
        ->and($rows[0]['original_filename'])->toBe('PIC.PNG')
        ->and($rows[0]['path'])->toBe($media->path)
        ->and($media->path)->toEndWith('.png')
        ->and(file_exists($stored))->toBeTrue()
        ->and($app->container->get(UrlGeneratorInterface::class)->url($media))->toBe('/storage/' . $media->path);
});

it('attaches, finds and detaches media for an integer id and for a string id', function (): void {
    $app = bootMediaWiring();
    migrateMediaWiring($app);
    $repository = $app->container->get(MediaAttachmentRepositoryInterface::class);
    $first = storeMediaRow($app, 'a.png')->id;
    $second = storeMediaRow($app, 'b.png')->id;
    $third = storeMediaRow($app, 'c.png')->id;

    $repository->attach($first, 'post', 7);
    $repository->attach($third, 'post', 7);
    $repository->attach($second, 'post', 'abc-1');

    expect($repository->findByAttachable('post', 7))->toBe([$first, $third])
        ->and($repository->findByAttachable('post', '7'))->toBe([$first, $third])
        ->and($repository->findByAttachable('post', 'abc-1'))->toBe([$second])
        ->and($repository->findByAttachable('page', 7))->toBeEmpty();

    $repository->detach($first, 'post', '7');

    expect($repository->findByAttachable('post', 7))->toBe([$third])
        ->and($repository->findByAttachable('post', 'abc-1'))->toBe([$second]);

    $repository->detach($first, 'post', 7);

    expect($repository->findByAttachable('post', 7))->toBe([$third])
        ->and($repository->findByAttachable('post', 'abc-1'))->toBe([$second]);

    $repository->detach($second, 'post', 'abc-1');

    expect($repository->findByAttachable('post', 'abc-1'))->toBeEmpty()
        ->and($repository->findByAttachable('post', 7))->toBe([$third]);
});

it('returns attached media in the order it was attached', function (): void {
    $app = bootMediaWiring();
    migrateMediaWiring($app);
    $repository = $app->container->get(MediaAttachmentRepositoryInterface::class);
    $first = storeMediaRow($app, 'a.png')->id;
    $second = storeMediaRow($app, 'b.png')->id;
    $third = storeMediaRow($app, 'c.png')->id;

    $repository->attach($third, 'post', 7);
    $repository->attach($first, 'post', 7);
    $repository->attach($second, 'post', 7);

    // SQLite then returns every select without an ORDER BY in reverse, so only an ORDER BY can give the order.
    $app->container->get(ConnectionInterface::class)->execute('PRAGMA reverse_unordered_selects = ON');

    expect($repository->findByAttachable('post', 7))->toBe([$third, $first, $second]);
});

it('loads many media rows with one query and none for an empty list', function (): void {
    $app = bootMediaWiring(recordQueries: true);
    migrateMediaWiring($app);
    $repository = $app->container->get(MediaRepositoryInterface::class);
    /** @var RecordingSqliteConnection $connection */
    $connection = $app->container->get(ConnectionInterface::class);
    $ids = array_map(fn (string $name): int => storeMediaRow($app, $name)->id, ['a.png', 'b.png', 'c.png', 'd.png']);
    $connection->queries = [];

    $none = $repository->findMany([]);

    expect($none)->toBeEmpty()
        ->and($connection->queries)->toBeEmpty();

    $found = $repository->findMany([$ids[1], $ids[3], 999]);
    $foundIds = array_map(fn (Media $media): int => $media->id, $found);
    sort($foundIds);

    expect($found)->toContainOnlyInstancesOf(Media::class)
        ->and($foundIds)->toBe([$ids[1], $ids[3]])
        ->and($connection->queries)->toHaveCount(1);
});

it('deletes the file and the row', function (): void {
    $app = bootMediaWiring();
    migrateMediaWiring($app);
    $manager = $app->container->get(MediaManagerInterface::class);
    $repository = $app->container->get(MediaRepositoryInterface::class);
    $media = uploadMediaPic($app);
    $other = storeMediaRow($app, 'other.png');
    $stored = mediaWiringState()['project'] . '/storage/public/' . $media->path;

    expect(file_exists($stored))->toBeTrue();

    $repository->delete(999);
    $manager->delete($media);
    $rows = $app->container->get(ConnectionInterface::class)->query('SELECT id FROM media');

    expect(file_exists($stored))->toBeFalse()
        ->and($repository->find($media->id))->toBeNull()
        ->and($rows)->toHaveCount(1)
        ->and($rows[0]['id'])->toBe($other->id);
});

it('sets the creation and update time from the clock in the database timezone', function (): void {
    $app = bootMediaWiring('America/New_York');
    $clock = new FakeClock('2031-02-28 12:00:00 UTC');
    $app->container->instance(ClockInterface::class, $clock);
    migrateMediaWiring($app);
    $repository = $app->container->get(MediaRepositoryInterface::class);

    $media = storeMediaRow($app, 'a.png');
    $found = $repository->find($media->id);

    expect($media->createdAt)->toBe('2031-02-28 07:00:00')
        ->and($media->updatedAt)->toBe('2031-02-28 07:00:00')
        ->and($found->createdAt)->toBe('2031-02-28 07:00:00')
        ->and($found->updatedAt)->toBe('2031-02-28 07:00:00');

    $kept = new Media();
    $kept->createdAt = '2030-01-01 00:00:00';
    $repository->save($kept);

    expect($kept->createdAt)->toBe('2030-01-01 00:00:00')
        ->and($kept->updatedAt)->toBe('2031-02-28 07:00:00');
});

it('moves only the update time when stored media is saved again', function (): void {
    $app = bootMediaWiring('America/New_York');
    $clock = new FakeClock('2031-02-28 12:00:00 UTC');
    $app->container->instance(ClockInterface::class, $clock);
    migrateMediaWiring($app);
    $repository = $app->container->get(MediaRepositoryInterface::class);
    $media = storeMediaRow($app, 'a.png');

    $clock->setNow('2031-03-01 09:30:00 UTC');
    $media->filename = 'renamed.png';
    $saved = $repository->save($media);
    $found = $repository->find($media->id);

    expect($saved)->toBe($media)
        ->and($media->createdAt)->toBe('2031-02-28 07:00:00')
        ->and($media->updatedAt)->toBe('2031-03-01 04:30:00')
        ->and($found->filename)->toBe('renamed.png')
        ->and($found->createdAt)->toBe('2031-02-28 07:00:00')
        ->and($found->updatedAt)->toBe('2031-03-01 04:30:00');
});
