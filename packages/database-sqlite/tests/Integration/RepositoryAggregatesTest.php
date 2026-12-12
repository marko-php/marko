<?php

declare(strict_types=1);

namespace Marko\Database\Sqlite\Tests\Integration;

use Marko\Core\Application;
use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Table;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Entity\Entity;
use Marko\Database\Repository\Repository;
use Marko\Database\Repository\RepositoryQueryBuilder;

#[Table('aggregate_users')]
class AggregateUser extends Entity
{
    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(length: 50)]
    public string $name = '';
}

/**
 * @extends Repository<AggregateUser>
 */
class AggregateUserRepository extends Repository
{
    protected const string ENTITY_CLASS = AggregateUser::class;
}

#[Table('aggregate_posts')]
class AggregatePost extends Entity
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

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(length: 10)]
    public string $publishedOn = '';

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column]
    public float $price = 0.0;
}

/**
 * @extends Repository<AggregatePost>
 */
class AggregatePostRepository extends Repository
{
    protected const string ENTITY_CLASS = AggregatePost::class;
}

/**
 * Build a project whose vendor/marko/* link to this monorepo, with an
 * in-memory SQLite database, for booting a real application.
 */
function aggregateProject(): string
{
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-aggregates-' . bin2hex(random_bytes(6));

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
 * Delete a project built by aggregateProject(). Symlinks are unlinked, never followed.
 */
function aggregateCleanup(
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
            aggregateCleanup("$path/$item");
        }
    }

    rmdir($path);
}

/**
 * Create the tables and seed two users and three posts through the booted application's connection.
 */
function aggregateSeed(
    Application $app,
): void {
    $connection = $app->container->get(ConnectionInterface::class);

    $connection->execute(
        'CREATE TABLE aggregate_users (id INTEGER PRIMARY KEY AUTOINCREMENT, name VARCHAR(50) NOT NULL)',
    );
    $connection->execute(
        'CREATE TABLE aggregate_posts (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, tenant_id INTEGER NOT NULL, title VARCHAR(50) NOT NULL, published_on TEXT NOT NULL, price DECIMAL(10,2) NOT NULL)',
    );

    $connection->execute("INSERT INTO aggregate_users (name) VALUES ('Alice')");
    $connection->execute("INSERT INTO aggregate_users (name) VALUES ('Bob')");

    $connection->execute(
        "INSERT INTO aggregate_posts (user_id, tenant_id, title, published_on, price) VALUES (1, 1, 'one', '2026-01-02', 10.5)",
    );
    $connection->execute(
        "INSERT INTO aggregate_posts (user_id, tenant_id, title, published_on, price) VALUES (1, 1, 'two', '2025-01-01', 2)",
    );
    $connection->execute(
        "INSERT INTO aggregate_posts (user_id, tenant_id, title, published_on, price) VALUES (2, 2, 'three', '2025-06-01', 3)",
    );
}

describe('Repository query() aggregates', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
            $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
            unset($_ENV[$key]);
            putenv($key);
        }

        $this->base = aggregateProject();
        $this->app = Application::boot($this->base);
        aggregateSeed($this->app);
        $this->users = $this->app->container->get(AggregateUserRepository::class);
        $this->posts = $this->app->container->get(AggregatePostRepository::class);
    });

    afterEach(function (): void {
        $this->app->shutdown();
        aggregateCleanup($this->base);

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

    it('counts the joined rows when the query has a join', function (): void {
        $join = fn (): RepositoryQueryBuilder => $this->users->query()
            ->join('aggregate_posts', 'aggregate_posts.user_id', '=', 'aggregate_users.id');

        expect($join()->count())
            ->toBe(3)
            ->and($join()->get())->toHaveCount(3);
    });

    it('filters an aggregate on a column of a joined table', function (): void {
        $count = $this->users->query()
            ->join('aggregate_posts', 'aggregate_posts.user_id', '=', 'aggregate_users.id')
            ->where('aggregate_posts.title', '=', 'one')
            ->count();

        expect($count)->toBe(1);
    });

    it('can count on a builder after first has been called', function (): void {
        $query = $this->posts->query();

        $query->first();

        expect($query->count())->toBe(3);
    });

    it('returns the latest date string from max on a date column', function (): void {
        expect($this->posts->query()->max('published_on'))
            ->toBe('2026-01-02')
            ->and($this->posts->query()->min('published_on'))->toBe('2025-01-01');
    });

    it('returns text from min and max on a text column', function (): void {
        expect($this->posts->query()->max('title'))
            ->toBe('two')
            ->and($this->posts->query()->min('title'))->toBe('one');
    });

    it('still returns int or float from min and max on a numeric column', function (): void {
        expect($this->posts->query()->max('price'))
            ->toBe(10.5)
            ->and($this->posts->query()->max('id'))->toBe(3);
    });

    it('returns null from min and max when no row matches', function (): void {
        $none = fn (): RepositoryQueryBuilder => $this->posts->query()->where('title', '=', 'missing');

        expect($none()->min('title'))
            ->toBeNull()
            ->and($none()->max('title'))->toBeNull()
            ->and($none()->min('price'))->toBeNull()
            ->and($none()->max('id'))->toBeNull();
    });
});
