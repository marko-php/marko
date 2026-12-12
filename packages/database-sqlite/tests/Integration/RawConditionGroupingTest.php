<?php

declare(strict_types=1);

namespace Marko\Database\Sqlite\Tests\Integration;

use Marko\Core\Application;
use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\HasMany;
use Marko\Database\Attributes\Table;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Entity\Entity;
use Marko\Database\Entity\EntityCollection;
use Marko\Database\Query\EntityQueryBuilderInterface;
use Marko\Database\Repository\Repository;

#[Table('raw_group_users')]
class RawGroupUser extends Entity
{
    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[HasMany(entityClass: RawGroupPost::class, foreignKey: 'userId')]
    public EntityCollection $posts;
}

#[Table('raw_group_posts')]
class RawGroupPost extends Entity
{
    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column]
    public int $userId = 0;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column]
    public int $tenantId = 0;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(length: 50)]
    public string $title = '';
}

/**
 * @extends Repository<RawGroupUser>
 */
class RawGroupUserRepository extends Repository
{
    protected const string ENTITY_CLASS = RawGroupUser::class;
}

/**
 * @extends Repository<RawGroupPost>
 */
class RawGroupPostRepository extends Repository
{
    protected const string ENTITY_CLASS = RawGroupPost::class;
}

/**
 * Build a project whose vendor/marko/* link to this monorepo, with an
 * in-memory SQLite database, for booting a real application.
 */
function rawGroupProject(): string
{
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-raw-group-' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir("$base/app", 0755, true);

    foreach (['core', 'clock', 'database', 'database-sqlite'] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents(
        "$base/config/database.php",
        "<?php\n\nreturn ['driver' => 'sqlite', 'database' => ':memory:'];\n",
    );

    return $base;
}

/**
 * Delete a project built by rawGroupProject(). Symlinks are unlinked, never followed.
 */
function rawGroupCleanup(
    string $path,
): void {
    if (
        is_link($path)
        || is_file($path)
    ) {
        unlink($path);

        return;
    }

    if (!is_dir($path)) {
        return;
    }

    foreach (scandir($path) ?: [] as $item) {
        if (
            $item !== '.'
            && $item !== '..'
        ) {
            rawGroupCleanup("$path/$item");
        }
    }

    rmdir($path);
}

/**
 * Create the tables and seed two users and three posts through the booted application's connection.
 */
function rawGroupSeed(
    Application $app,
): void {
    $connection = $app->container->get(ConnectionInterface::class);

    $connection->execute('CREATE TABLE raw_group_users (id INTEGER PRIMARY KEY AUTOINCREMENT)');
    $connection->execute(
        'CREATE TABLE raw_group_posts (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, tenant_id INTEGER NOT NULL, title VARCHAR(50) NOT NULL)',
    );

    $connection->execute('INSERT INTO raw_group_users (id) VALUES (1), (2)');
    $connection->execute(
        "INSERT INTO raw_group_posts (id, user_id, tenant_id, title) VALUES (1, 1, 1, 'one'), (2, 1, 1, 'two'), (3, 2, 2, 'other tenant')",
    );
}

describe('Repository query() raw where grouping', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
            $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
            unset($_ENV[$key]);
            putenv($key);
        }

        $this->base = rawGroupProject();
        $this->app = Application::boot($this->base);
        rawGroupSeed($this->app);
        $this->users = $this->app->container->get(RawGroupUserRepository::class);
        $this->posts = $this->app->container->get(RawGroupPostRepository::class);
    });

    afterEach(function (): void {
        $this->app->shutdown();
        rawGroupCleanup($this->base);

        foreach ($this->savedEnv as $key => [$env, $process]) {
            unset($_ENV[$key]);
            putenv($key);

            if ($env !== null) {
                $_ENV[$key] = $env;
            }

            if ($process !== false) {
                putenv("$key=$process");
            }
        }
    });

    it('returns only the scoped rows when whereRaw contains OR', function (): void {
        $rows = $this->posts->query()
            ->where('tenant_id', '=', 1)
            ->whereRaw('title = ? OR title = ?', ['one', 'other tenant'])
            ->get();

        expect(array_map(intval(?), array_column($rows, 'id')))->toBe([1]);
    });

    it('deletes only the scoped rows when whereRaw contains OR', function (): void {
        $this->posts->query()
            ->where('tenant_id', '=', 1)
            ->whereRaw('title = ? OR title = ?', ['one', 'other tenant'])
            ->delete();

        $left = $this->posts->query()->orderBy('id')->get();

        expect(array_map(intval(?), array_column($left, 'id')))->toBe([2, 3]);
    });

    it('applies a whereHas constraint containing whereRaw OR to the related rows only', function (): void {
        $rows = $this->users->query()
            ->whereHas(
                'posts',
                fn (EntityQueryBuilderInterface $query) => $query->whereRaw("title = 'one' OR title = 'one'"),
            )
            ->get();

        expect(array_map(intval(?), array_column($rows, 'id')))->toBe([1]);
    });

    it('applies a whereDoesntHave constraint containing whereRaw OR to the related rows only', function (): void {
        $rows = $this->users->query()
            ->whereDoesntHave(
                'posts',
                fn (EntityQueryBuilderInterface $query) => $query->whereRaw("title = 'one' OR title = 'one'"),
            )
            ->get();

        expect(array_map(intval(?), array_column($rows, 'id')))->toBe([2]);
    });
});
