<?php

declare(strict_types=1);

namespace Marko\Database\Sqlite\Tests\Integration;

use Marko\Core\Container\Container;
use Marko\Database\Attributes\BelongsToMany;
use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\HasMany;
use Marko\Database\Attributes\Table;
use Marko\Database\Entity\Entity;
use Marko\Database\Entity\EntityHydrator;
use Marko\Database\Entity\EntityMetadataFactory;
use Marko\Database\Query\EntityQueryBuilderInterface;
use Marko\Database\Repository\Repository;
use Marko\Database\Sqlite\Query\SqliteQueryBuilderFactory;
use Marko\Database\Sqlite\Tests\Fixtures\SqliteMigrations;
use Marko\Database\Sqlite\Tests\Fixtures\SqliteTestDatabase;

#[Table('or_group_comments')]
class OrGroupComment extends Entity
{
    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(primaryKey: true, autoIncrement: true)]
    public int $id;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column]
    public int $postId;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(length: 20)]
    public string $status = '';

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column]
    public int $flagged = 0;
}

#[Table('or_group_tags')]
class OrGroupTag extends Entity
{
    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(primaryKey: true, autoIncrement: true)]
    public int $id;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(length: 20)]
    public string $label = '';
}

#[Table('or_group_post_tags')]
class OrGroupPostTag extends Entity
{
    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(primaryKey: true, autoIncrement: true)]
    public int $id;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column]
    public int $postId;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column]
    public int $tagId;
}

#[Table('or_group_posts')]
class OrGroupPost extends Entity
{
    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(primaryKey: true, autoIncrement: true)]
    public int $id;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(length: 50)]
    public string $title = '';

    /** @var array<OrGroupComment> */
    #[HasMany(OrGroupComment::class, foreignKey: 'postId')]
    public array $comments = [];

    /** @var array<OrGroupTag> */
    #[BelongsToMany(OrGroupTag::class, pivotClass: OrGroupPostTag::class, foreignKey: 'postId', relatedKey: 'tagId')]
    public array $tags = [];
}

/**
 * @extends Repository<OrGroupPost>
 */
class OrGroupPostRepository extends Repository
{
    protected const string ENTITY_CLASS = OrGroupPost::class;
}

/**
 * Seeds posts A (id 1) and B (id 2). Only B owns an approved comment and a vip tag; A owns a flagged-free
 * pending comment and a plain tag, so an OR branch that escapes the correlation could only match through B's rows.
 *
 * @param callable(OrGroupPostRepository): void $callback
 */
function withOrGroupPosts(
    callable $callback,
): void {
    SqliteTestDatabase::using(
        SqliteTestDatabase::MEMORY,
        function (SqliteTestDatabase $database) use ($callback): void {
            foreach ([new OrGroupPost(), new OrGroupComment(), new OrGroupTag(), new OrGroupPostTag()] as $entity) {
                SqliteMigrations::migrate($database, SqliteMigrations::schema($entity));
            }

            $connection = $database->connection;
            $connection->execute("INSERT INTO or_group_posts (title) VALUES ('A'), ('B')");
            $connection->execute(
                "INSERT INTO or_group_comments (post_id, status, flagged) VALUES (1, 'pending', 0), (2, 'approved', 0)",
            );
            $connection->execute("INSERT INTO or_group_tags (label) VALUES ('plain'), ('vip')");
            $connection->execute('INSERT INTO or_group_post_tags (post_id, tag_id) VALUES (1, 1), (2, 2)');

            $metadataFactory = new EntityMetadataFactory();
            $callback(new OrGroupPostRepository(
                $connection,
                $metadataFactory,
                new EntityHydrator($metadataFactory),
                new SqliteQueryBuilderFactory($connection, new Container()),
            ));
        },
    );
}

/**
 * @param array<array<string, mixed>> $rows
 * @return array<mixed>
 */
function orGroupTitles(
    array $rows,
): array {
    return array_column($rows, 'title');
}

describe('SQLite whereHas with orWhere', function (): void {
    it('returns only parents that own a matching child when a whereHas constraint uses orWhere', function (): void {
        withOrGroupPosts(function (OrGroupPostRepository $posts): void {
            $found = $posts->query()->whereHas(
                'comments',
                fn (EntityQueryBuilderInterface $query) => $query
                    ->where('status', '=', 'approved')
                    ->orWhere('flagged', '=', 1),
            )->get();

            expect(orGroupTitles($found))->toBe(['B']);
        });
    });

    it(
        'excludes only parents that own a matching child when a whereDoesntHave constraint uses orWhere',
        function (): void {
            withOrGroupPosts(function (OrGroupPostRepository $posts): void {
                $found = $posts->query()->whereDoesntHave(
                    'comments',
                    fn (EntityQueryBuilderInterface $query) => $query
                        ->where('status', '=', 'approved')
                        ->orWhere('flagged', '=', 1),
                )->get();

                expect(orGroupTitles($found))->toBe(['A']);
            });
        },
    );

    it('keeps an orWhere inside a belongs-to-many whereHas constraint correlated to the pivot', function (): void {
        withOrGroupPosts(function (OrGroupPostRepository $posts): void {
            $found = $posts->query()->whereHas(
                'tags',
                fn (EntityQueryBuilderInterface $query) => $query
                    ->where('label', '=', 'vip')
                    ->orWhere('label', '=', 'missing'),
            )->get();

            expect(orGroupTitles($found))->toBe(['B']);
        });
    });
});
