<?php

declare(strict_types=1);

namespace Marko\Database\Tests\Repository;

use DateTimeImmutable;
use DateTimeZone;
use Marko\Core\Container\Container;
use Marko\Database\Attributes\Cast;
use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Encrypted;
use Marko\Database\Attributes\HasMany;
use Marko\Database\Attributes\Table;
use Marko\Database\Entity\Cast\CastInterface;
use Marko\Database\Entity\Cast\CastResolver;
use Marko\Database\Entity\Entity;
use Marko\Database\Entity\EntityHydrator;
use Marko\Database\Entity\EntityMetadataFactory;
use Marko\Database\Entity\PropertyMetadata;
use Marko\Database\Exceptions\EntityException;
use Marko\Database\Query\QueryBuilderFactoryInterface;
use Marko\Database\Query\QueryBuilderInterface;
use Marko\Database\Query\Sql;
use Marko\Database\Repository\RelationshipExistsCompiler;
use Marko\Database\Repository\RepositoryQueryBuilder;
use Marko\Database\Tests\Query\BracketDialectQueryBuilder;
use Marko\Database\Tests\Query\RecordingQueryConnection;
use Marko\Encryption\Contracts\EncryptorInterface;
use Marko\Testing\Fake\FakeEncryptor;
use Stringable;

class DayFirstDateCast implements CastInterface
{
    public static int $calls = 0;

    public function toPhp(
        mixed $value,
        PropertyMetadata $meta,
    ): DateTimeImmutable|false {
        return DateTimeImmutable::createFromFormat('d/m/Y', (string) $value);
    }

    public function toDatabase(
        mixed $value,
        PropertyMetadata $meta,
    ): mixed {
        self::$calls++;

        return $value instanceof DateTimeImmutable ? $value->format('d/m/Y') : $value;
    }
}

enum QvStatus: string
{
    case Published = 'published';
}

class ShoutedStatusCast implements CastInterface
{
    public function toPhp(
        mixed $value,
        PropertyMetadata $meta,
    ): QvStatus {
        return QvStatus::from(strtolower((string) $value));
    }

    public function toDatabase(
        mixed $value,
        PropertyMetadata $meta,
    ): mixed {
        return $value instanceof QvStatus ? strtoupper($value->value) : $value;
    }
}

#[Table('qv_posts')]
class QvPost extends Entity
{
    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column]
    #[Cast(DayFirstDateCast::class)]
    public ?DateTimeImmutable $publishedAt = null;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column]
    #[Cast(ShoutedStatusCast::class)]
    public ?QvStatus $status = null;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column]
    public int $authorId = 0;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column]
    #[Encrypted]
    public ?DateTimeImmutable $secretAt = null;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column]
    #[Encrypted]
    public ?string $secretNote = null;
}

#[Table('qv_authors')]
class QvAuthor extends Entity
{
    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column]
    public int $blogId = 0;

    /** @var QvPost[] */
    #[HasMany(QvPost::class, foreignKey: 'authorId')]
    public array $posts = [];
}

#[Table('qv_blogs')]
class QvBlog extends Entity
{
    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    /** @var QvAuthor[] */
    #[HasMany(QvAuthor::class, foreignKey: 'blogId')]
    public array $authors = [];
}

/**
 * @param class-string<Entity> $entityClass
 */
function qvBuilder(
    RecordingQueryConnection $connection,
    string $entityClass = QvPost::class,
    ?FakeEncryptor $encryptor = null,
): RepositoryQueryBuilder {
    $container = new Container();
    $container->instance(EncryptorInterface::class, $encryptor ?? new FakeEncryptor());

    $factory = new readonly class ($connection) implements QueryBuilderFactoryInterface
    {
        public function __construct(
            private RecordingQueryConnection $connection,
        ) {}

        public function create(): QueryBuilderInterface
        {
            return new BracketDialectQueryBuilder($this->connection, $this);
        }
    };
    $metadataFactory = new EntityMetadataFactory($container);
    $metadata = $metadataFactory->parse($entityClass);

    return new RepositoryQueryBuilder(
        $factory->create()->table($metadata->tableName),
        new EntityHydrator($metadataFactory, new CastResolver($container)),
        $metadata,
        $entityClass,
        relationshipExistsCompiler: new RelationshipExistsCompiler($metadataFactory, $factory),
    );
}

describe('RepositoryQueryBuilder casts', function (): void {
    it('converts a date on a mapped column with the property\'s cast', function (): void {
        $connection = new RecordingQueryConnection();
        $date = new DateTimeImmutable('2026-03-02 10:00:00', new DateTimeZone('UTC'));

        qvBuilder($connection)->where('published_at', '>', $date)->get();

        expect($connection->lastQueryBindings)->toBe(['02/03/2026']);
    });

    it(
        'converts enums and dates in whereIn(), whereNotIn() and orWhere() with the property\'s cast',
        function (): void {
            $connection = new RecordingQueryConnection();
            $date = new DateTimeImmutable('2026-03-02 10:00:00', new DateTimeZone('UTC'));

            qvBuilder($connection)
                ->whereIn('status', [QvStatus::Published, 'draft'])
                ->whereNotIn('published_at', [$date])
                ->orWhere('status', '=', QvStatus::Published)
                ->get();

            expect($connection->lastQueryBindings)->toBe(['PUBLISHED', 'PUBLISHED', 'draft', '02/03/2026']);
        },
    );

    it('maps a column qualified with the query\'s table or alias, but not another table\'s', function (): void {
        $connection = new RecordingQueryConnection();
        $date = new DateTimeImmutable('2026-03-02 10:00:00', new DateTimeZone('UTC'));

        qvBuilder($connection)->where('qv_posts.published_at', '>', $date)->get();
        $byTable = $connection->lastQueryBindings;

        qvBuilder($connection)->table('qv_posts', 'p')->where('p.published_at', '>', $date)->get();
        $byAlias = $connection->lastQueryBindings;

        qvBuilder($connection)->where('other.published_at', '>', $date)->get();
        $byOtherTable = $connection->lastQueryBindings;

        qvBuilder($connection)->table('qv_posts', 'p')->where('qv_posts.published_at', '>', $date)->get();
        $byHiddenTable = $connection->lastQueryBindings;

        expect($byTable)->toBe(['02/03/2026'])
            ->and($byAlias)->toBe(['02/03/2026'])
            ->and($byOtherTable)->toBe(['2026-03-02 10:00:00'])
            ->and($byHiddenTable)->toBe(['2026-03-02 10:00:00']);
    });

    it('converts a date in a whereHas() constraint with the related entity\'s cast', function (): void {
        $connection = new RecordingQueryConnection();
        $date = new DateTimeImmutable('2026-03-02 10:00:00', new DateTimeZone('UTC'));

        qvBuilder($connection, QvAuthor::class)
            ->whereHas('posts', fn (RepositoryQueryBuilder $posts) => $posts->where('published_at', '>', $date))
            ->get();
        $plain = $connection->lastQueryBindings;

        qvBuilder($connection, QvAuthor::class)
            ->whereHas(
                'posts',
                fn (RepositoryQueryBuilder $posts) => $posts->where('marko_rel_1.published_at', '>', $date),
            )
            ->get();
        $qualified = $connection->lastQueryBindings;

        qvBuilder($connection, QvBlog::class)
            ->whereHas(
                'authors.posts',
                fn (RepositoryQueryBuilder $posts) => $posts->where('marko_rel_2.published_at', '>', $date),
            )
            ->get();
        $dotted = $connection->lastQueryBindings;

        expect($plain)->toBe(['02/03/2026'])
            ->and($qualified)->toBe(['02/03/2026'])
            ->and($dotted)->toBe(['02/03/2026']);
    });

    it('passes strings and ints on a mapped column through unchanged', function (): void {
        $connection = new RecordingQueryConnection();
        DayFirstDateCast::$calls = 0;

        qvBuilder($connection)
            ->where('published_at', '>', '2026-03-02')
            ->whereIn('published_at', ['2026-03-03', 5])
            ->get();
        $selected = $connection->lastQueryBindings;

        qvBuilder($connection)->insert(['published_at' => '2026-03-04', 'author_id' => 7]);

        expect($selected)->toBe(['2026-03-02', '2026-03-03', 5])
            ->and($connection->lastExecuteBindings)->toBe(['2026-03-04', 7])
            ->and(DayFirstDateCast::$calls)->toBe(0);
    });

    it('passes a date on an unmapped column on to the query builder', function (): void {
        $connection = new RecordingQueryConnection();
        $date = new DateTimeImmutable('2026-03-02 10:00:00', new DateTimeZone('UTC'));

        qvBuilder($connection)->where('archived_at', '>', $date)->get();
        $selected = $connection->lastQueryBindings;

        qvBuilder($connection)->insert(['archived_at' => $date]);

        expect($selected)->toBe(['2026-03-02 10:00:00'])
            ->and($connection->lastExecuteBindings)->toBe(['2026-03-02 10:00:00']);
    });

    it('throws for a date in a condition on an encrypted property', function (): void {
        $connection = new RecordingQueryConnection();
        $date = new DateTimeImmutable('2026-03-02 10:00:00', new DateTimeZone('UTC'));

        expect(fn () => qvBuilder($connection)->where('secret_at', '=', $date))
            ->toThrow(EntityException::class, 'secretAt')
            ->and(fn () => qvBuilder($connection)->whereIn('secret_at', [$date]))
            ->toThrow(EntityException::class, 'secretAt');
    });

    it('encrypts a date written to an encrypted property', function (): void {
        $connection = new RecordingQueryConnection();
        $encryptor = new FakeEncryptor();
        $date = new DateTimeImmutable('2026-03-02 10:00:00', new DateTimeZone('UTC'));

        qvBuilder($connection, encryptor: $encryptor)->insert(['secret_at' => $date]);

        expect($encryptor->encrypted)->toHaveCount(1)
            ->and($encryptor->encrypted[0]['value'])->toBe('2026-03-02 10:00:00')
            ->and($connection->lastExecuteBindings)->toBe([$encryptor->encrypted[0]['encrypted']]);
    });

    it('encrypts a date or enum written to an encrypted string property', function (): void {
        $connection = new RecordingQueryConnection();
        $encryptor = new FakeEncryptor();
        $date = new DateTimeImmutable('2026-03-02 10:00:00', new DateTimeZone('UTC'));
        $stringableDate = new class ('2026-03-02 10:00:00') extends DateTimeImmutable implements Stringable
        {
            public function __toString(): string
            {
                return 'stringable-date';
            }
        };

        $builder = qvBuilder($connection, encryptor: $encryptor);
        $builder->insert(['secret_note' => $date]);
        $builder->insert(['secret_note' => QvStatus::Published]);
        $builder->insert(['secret_note' => $stringableDate]);

        expect(array_column($encryptor->encrypted, 'value'))
            ->toBe(['2026-03-02 10:00:00', 'published', 'stringable-date']);
    });

    it('converts dates and enums in insert(), update() and upsert() with the property\'s cast', function (): void {
        $connection = new RecordingQueryConnection();
        $date = new DateTimeImmutable('2026-03-02 10:00:00', new DateTimeZone('UTC'));
        $data = ['published_at' => $date, 'status' => QvStatus::Published];

        qvBuilder($connection)->insert($data);
        $inserted = $connection->lastExecuteBindings;

        qvBuilder($connection)->where('id', '=', 1)->update($data);
        $updated = $connection->lastExecuteBindings;

        qvBuilder($connection)->upsert([['id' => 1] + $data, ['id' => 2] + $data], ['id']);
        $upserted = $connection->lastExecuteBindings;

        expect($inserted)->toBe(['02/03/2026', 'PUBLISHED'])
            ->and($updated)->toBe(['02/03/2026', 'PUBLISHED', 1])
            ->and($upserted)->toBe([1, '02/03/2026', 'PUBLISHED', 2, '02/03/2026', 'PUBLISHED']);
    });

    it(
        'converts dates and enums in the data of updateReturning() on a repository query and returns raw rows',
        function (): void {
            $row = ['id' => 1, 'published_at' => '02/03/2026', 'status' => 'PUBLISHED'];
            $connection = new RecordingQueryConnection(rows: [$row]);
            $date = new DateTimeImmutable('2026-03-02 10:00:00', new DateTimeZone('UTC'));

            $rows = qvBuilder($connection)
                ->where('id', '=', 1)
                ->updateReturning(['published_at' => $date, 'status' => QvStatus::Published], ['*']);

            expect($connection->lastQuerySql)
                ->toBe('UPDATE [qv_posts] SET [published_at] = ?, [status] = ? WHERE [id] = ? RETURNING *')
                ->and($connection->lastQueryBindings)->toBe(['02/03/2026', 'PUBLISHED', 1])
                ->and($rows)->toBe([$row]);
        },
    );

    it('passes expressions and increment() through a repository query', function (): void {
        $connection = new RecordingQueryConnection();
        $expression = Sql::expr('COALESCE(published_at, ?)', ['2026-03-02']);

        qvBuilder($connection)->where('id', '=', 1)->update(['published_at' => $expression]);
        $updated = [$connection->lastExecuteSql, $connection->lastExecuteBindings];

        $affected = qvBuilder($connection)->where('id', '=', 1)->increment('author_id', 2);

        expect($updated)->toBe(
            ['UPDATE [qv_posts] SET [published_at] = COALESCE(published_at, ?) WHERE [id] = ?', ['2026-03-02', 1]],
        )
            ->and($affected)->toBe(1)
            ->and($connection->lastExecuteSql)->toBe(
                'UPDATE [qv_posts] SET [author_id] = [author_id] + ? WHERE [id] = ?',
            )
            ->and($connection->lastExecuteBindings)->toBe([2, 1]);
    });
});
