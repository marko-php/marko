<?php

declare(strict_types=1);

namespace Marko\Database\Sqlite\Tests\Integration;

use Marko\Core\Application;
use Marko\Database\Attributes\BelongsTo;
use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\HasMany;
use Marko\Database\Attributes\Table;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Entity\Entity;
use Marko\Database\Entity\EntityCollection;
use Marko\Database\Query\EntityQueryBuilderInterface;
use Marko\Database\Repository\Repository;

#[Table('query_with_users')]
class QueryWithUser extends Entity
{
    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(length: 50)]
    public string $name = '';
}

#[Table('query_with_comments')]
class QueryWithComment extends Entity
{
    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column]
    public int $postId = 0;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column]
    public int $userId = 0;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[BelongsTo(entityClass: QueryWithUser::class, foreignKey: 'userId')]
    public ?QueryWithUser $author = null;
}

#[Table('query_with_posts')]
class QueryWithPost extends Entity
{
    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column]
    public int $userId = 0;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[BelongsTo(entityClass: QueryWithUser::class, foreignKey: 'userId')]
    public ?QueryWithUser $user = null;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[HasMany(entityClass: QueryWithComment::class, foreignKey: 'postId')]
    public EntityCollection $comments;
}

/**
 * @extends Repository<QueryWithPost>
 */
class QueryWithPostRepository extends Repository
{
    protected const string ENTITY_CLASS = QueryWithPost::class;
}

/**
 * Build a project whose vendor/marko/* link to this monorepo, with an
 * in-memory SQLite database, for booting a real application.
 */
function queryWithProject(): string
{
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-query-with-' . bin2hex(random_bytes(6));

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
 * Delete a project built by queryWithProject(). Symlinks are unlinked, never followed.
 */
function queryWithCleanup(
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
            queryWithCleanup("$path/$item");
        }
    }

    rmdir($path);
}

/**
 * Create the tables and one user, post and comment through the booted application's connection.
 */
function queryWithSeed(
    Application $app,
): void {
    $connection = $app->container->get(ConnectionInterface::class);

    $connection->execute(
        'CREATE TABLE query_with_users (id INTEGER PRIMARY KEY AUTOINCREMENT, name VARCHAR(50) NOT NULL)',
    );
    $connection->execute(
        'CREATE TABLE query_with_posts (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL)',
    );
    $connection->execute(
        'CREATE TABLE query_with_comments (id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER NOT NULL, user_id INTEGER NOT NULL)',
    );

    $connection->execute("INSERT INTO query_with_users (name) VALUES ('Alice')");
    $connection->execute('INSERT INTO query_with_posts (user_id) VALUES (1)');
    $connection->execute('INSERT INTO query_with_comments (post_id, user_id) VALUES (1, 1)');
}

describe('Repository query() with()', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
            $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
            unset($_ENV[$key]);
            putenv($key);
        }

        $this->base = queryWithProject();
        $this->app = Application::boot($this->base);
        queryWithSeed($this->app);
        $this->repository = $this->app->container->get(QueryWithPostRepository::class);
    });

    afterEach(function (): void {
        $this->app->shutdown();
        queryWithCleanup($this->base);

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

    it('loads a relationship named in with on a repository query', function (): void {
        /** @var QueryWithPost $post */
        $post = $this->repository->query()->with('user')->getEntities()->first();

        expect($post->user)
            ->toBeInstanceOf(QueryWithUser::class)
            ->and($post->user->name)->toBe('Alice');
    });

    it('keeps the relationships of repository with when query is called', function (): void {
        /** @var QueryWithPost $post */
        $post = $this->repository->with('user')->query()->getEntities()->first();

        /** @var QueryWithPost $original */
        $original = $this->repository->query()->getEntities()->first();

        expect($post->user)
            ->toBeInstanceOf(QueryWithUser::class)
            ->and($post->user->name)->toBe('Alice')
            ->and($original->user)->toBeNull();
    });

    it('loads a relationship for firstEntity on a repository query', function (): void {
        /** @var QueryWithPost $post */
        $post = $this->repository->query()->with('user')->firstEntity();

        expect($post->user)
            ->toBeInstanceOf(QueryWithUser::class)
            ->and($post->user->name)->toBe('Alice');
    });

    it('loads nested relationships on a repository query', function (): void {
        /** @var QueryWithPost $post */
        $post = $this->repository->query()->with('comments.author')->getEntities()->first();

        /** @var QueryWithComment $comment */
        $comment = $post->comments->first();

        expect($comment)
            ->toBeInstanceOf(QueryWithComment::class)
            ->and($comment->author)->toBeInstanceOf(QueryWithUser::class)
            ->and($comment->author->name)->toBe('Alice');
    });

    it('merges relationships from repository with and query with', function (): void {
        /** @var QueryWithPost $post */
        $post = $this->repository->with('user')->query()->with('comments')->getEntities()->first();

        expect($post->user)
            ->toBeInstanceOf(QueryWithUser::class)
            ->and($post->comments)->toHaveCount(1);
    });

    it('accepts with inside a whereHas constraint on a repository query', function (): void {
        $connection = $this->app->container->get(ConnectionInterface::class);
        $connection->execute("INSERT INTO query_with_users (name) VALUES ('Bob')");
        $connection->execute('INSERT INTO query_with_posts (user_id) VALUES (2)');
        $connection->execute('INSERT INTO query_with_comments (post_id, user_id) VALUES (2, 2)');

        $posts = $this->repository->query()
            ->whereHas(
                'comments',
                fn (EntityQueryBuilderInterface $query) => $query->with('author')->where('user_id', '=', 2),
            )
            ->getEntities();

        expect($posts)->toHaveCount(1)
            ->and($posts->first()->id)->toBe(2);
    });
});
