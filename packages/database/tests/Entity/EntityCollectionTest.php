<?php

declare(strict_types=1);

namespace Marko\Database\Tests\Entity;

use Countable;
use DateTimeImmutable;
use IteratorAggregate;
use JsonException;
use JsonSerializable;
use Marko\Core\Support\JsonEncoder;
use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Encrypted;
use Marko\Database\Attributes\Table;
use Marko\Database\Entity\Entity;
use Marko\Database\Entity\EntityCollection;
use Marko\Database\Entity\EntityHydrator;
use Marko\Database\Entity\EntityMetadataFactory;
use Marko\Database\Exceptions\EntityException;
use Marko\Database\Repository\Repository;
use Marko\Database\Tests\Entity\Cast\Fixtures\RecordingSqliteConnection;
use SortDirection;
use SplFileInfo;
use stdClass;
use TypeError;

enum CollectionPostStatus: string
{
    case Draft = 'draft';
    case Live = 'live';
}

#[Table('collection_posts')]
class CollectionPost extends Entity
{
    /** @noinspection PhpUnused - Entity property for structural definition */
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    #[Column]
    public CollectionPostStatus $status = CollectionPostStatus::Draft;

    /** @noinspection PhpUnused - Entity property for structural definition */
    #[Column]
    public ?DateTimeImmutable $publishedAt = null;
}

class CollectionPostRepository extends Repository
{
    protected const string ENTITY_CLASS = CollectionPost::class;
}

/**
 * Saves four posts with the statuses draft, live, draft, draft and reads them back from SQLite.
 *
 * @return EntityCollection<CollectionPost>
 */
function savedCollectionPosts(): EntityCollection
{
    $connection = new RecordingSqliteConnection();
    $connection->createTable(
        'CREATE TABLE collection_posts (id INTEGER PRIMARY KEY AUTOINCREMENT, status TEXT NOT NULL, published_at TEXT)',
    );
    $repository = new CollectionPostRepository($connection, new EntityMetadataFactory(), new EntityHydrator());

    foreach ([CollectionPostStatus::Draft, CollectionPostStatus::Live, CollectionPostStatus::Draft, CollectionPostStatus::Draft] as $status) {
        $post = new CollectionPost();
        $post->status = $status;
        $repository->save($post);
    }

    return $repository->findAll();
}

enum CollectionPriority: int
{
    case Low = 1;
    case High = 2;
}

enum CollectionPlain
{
    case One;
}

class CollectionValue extends Entity
{
    public mixed $value = null;
}

class JsonCollectionComment extends Entity
{
    public int $id;

    public DateTimeImmutable $postedAt;
}

class JsonCollectionArticle extends Entity
{
    public int $id;

    /** @var list<JsonCollectionComment> */
    public array $comments;

    public EntityCollection $replies;
}

class JsonCollectionAccount extends Entity
{
    /** @noinspection PhpUnused - Entity property for structural definition */
    public string $name = 'Alice';

    /** @noinspection PhpUnused - Hidden from json on purpose */
    protected string $internalNote = 'staff only';

    /** @noinspection PhpUnused - Hidden from json on purpose */
    private string $passwordHash = 'x1y2';

    /** @noinspection PhpUnused - Entity property for structural definition */
    #[Column]
    #[Encrypted]
    public string $token = 'sealed';
}

class JsonCollectionFriend extends Entity
{
    public int $id;

    public EntityCollection $friends;
}

class JsonCollectionSummary extends EntityCollection implements JsonSerializable
{
    public function jsonSerialize(): mixed
    {
        return ['total' => $this->count()];
    }
}

// Fixture entity for tests
function makeEntity(
    int $id,
    string $name,
    ?string $role = null,
): Entity {
    $entity = new class () extends Entity
    {
        public int $id;

        public string $name;

        public ?string $role = null;
    };
    $entity->id = $id;
    $entity->name = $name;
    $entity->role = $role;

    return $entity;
}

function makeValue(
    mixed $value,
): CollectionValue {
    $entity = new CollectionValue();
    $entity->value = $value;

    return $entity;
}

describe('Construction & Basic Access', function (): void {
    it('creates an empty collection', function (): void {
        $collection = new EntityCollection([]);

        expect($collection->toArray())->toBeEmpty();
    });

    it('creates a collection from an array of entities', function (): void {
        $entity = makeEntity(1, 'Alice');
        $collection = new EntityCollection([$entity]);

        expect($collection->toArray())->toBe([$entity]);
    });

    it('returns the count of entities', function (): void {
        $collection = new EntityCollection([makeEntity(1, 'Alice'), makeEntity(2, 'Bob')]);

        expect($collection->count())->toBe(2);
    });

    it('returns true for isEmpty when collection has no entities', function (): void {
        $collection = new EntityCollection([]);

        expect($collection->isEmpty())->toBeTrue();
    });

    it('returns false for isEmpty when collection has entities', function (): void {
        $collection = new EntityCollection([makeEntity(1, 'Alice')]);

        expect($collection->isEmpty())->toBeFalse();
    });

    it('returns all entities as an array via toArray', function (): void {
        $entities = [makeEntity(1, 'Alice'), makeEntity(2, 'Bob')];
        $collection = new EntityCollection($entities);

        expect($collection->toArray())->toBe($entities);
    });

    it('returns a list from toArray when built from an array that is not a list', function (): void {
        $alice = makeEntity(1, 'Alice');
        $bob = makeEntity(2, 'Bob');
        $collection = new EntityCollection([7 => $alice, 3 => $bob]);

        expect(array_is_list($collection->toArray()))->toBeTrue()
            ->and($collection->toArray())->toBe([$alice, $bob])
            ->and(array_keys(iterator_to_array($collection)))->toBe([0, 1]);
    });

    it('is iterable via foreach', function (): void {
        $entities = [makeEntity(1, 'Alice'), makeEntity(2, 'Bob')];
        $collection = new EntityCollection($entities);

        $iterated = [];
        foreach ($collection as $entity) {
            $iterated[] = $entity;
        }

        expect($iterated)->toBe($entities);
    });

    it('implements Countable interface', function (): void {
        $collection = new EntityCollection([]);

        expect($collection)->toBeInstanceOf(Countable::class);
    });

    it('implements IteratorAggregate interface', function (): void {
        $collection = new EntityCollection([]);

        expect($collection)->toBeInstanceOf(IteratorAggregate::class);
    });
});

describe('Retrieval Methods', function (): void {
    it('returns the first entity or null when empty', function (): void {
        $collection = new EntityCollection([]);

        expect($collection->first())->toBeNull();
    });

    it('returns the last entity or null when empty', function (): void {
        $collection = new EntityCollection([]);

        expect($collection->last())->toBeNull();
    });

    it('returns the first entity from a non-empty collection', function (): void {
        $first = makeEntity(1, 'Alice');
        $collection = new EntityCollection([$first, makeEntity(2, 'Bob')]);

        expect($collection->first())->toBe($first);
    });

    it('returns the last entity from a non-empty collection', function (): void {
        $last = makeEntity(2, 'Bob');
        $collection = new EntityCollection([makeEntity(1, 'Alice'), $last]);

        expect($collection->last())->toBe($last);
    });
});

describe('Filtering & Transformation', function (): void {
    it('filters entities by callback returning new collection', function (): void {
        $alice = makeEntity(1, 'Alice');
        $bob = makeEntity(2, 'Bob');
        $collection = new EntityCollection([$alice, $bob]);

        $filtered = $collection->filter(fn (Entity $e): bool => $e->name === 'Alice'); // @phpstan-ignore-line

        expect($filtered->toArray())->toBe([$alice])
            ->and($filtered)->not->toBe($collection);
    });

    it('returns a list from filter when entities are removed', function (): void {
        $bob = makeEntity(2, 'Bob');
        $charlie = makeEntity(3, 'Charlie');
        $collection = new EntityCollection([makeEntity(1, 'Alice'), $bob, $charlie]);

        $filtered = $collection->filter(fn (Entity $e): bool => $e->name !== 'Alice'); // @phpstan-ignore-line

        expect(array_is_list($filtered->toArray()))->toBeTrue()
            ->and($filtered->toArray())->toBe([$bob, $charlie]);
    });

    it('maps entities to an array of transformed values', function (): void {
        $collection = new EntityCollection([makeEntity(1, 'Alice'), makeEntity(2, 'Bob')]);

        $names = $collection->map(fn (Entity $e): string => $e->name); // @phpstan-ignore-line

        expect($names)->toBe(['Alice', 'Bob']);
    });

    it('returns a list from map when built from an array that is not a list', function (): void {
        $collection = new EntityCollection([7 => makeEntity(1, 'Alice'), 3 => makeEntity(2, 'Bob')]);

        $names = $collection->map(fn (Entity $e): string => $e->name); // @phpstan-ignore-line

        expect($names)->toBe(['Alice', 'Bob']);
    });

    it('applies each callback to every entity and returns self for chaining', function (): void {
        $collection = new EntityCollection([makeEntity(1, 'Alice'), makeEntity(2, 'Bob')]);
        $seen = [];

        $result = $collection->each(function (Entity $e) use (&$seen): void {
            $seen[] = $e->name; // @phpstan-ignore-line
        });

        expect($seen)->toBe(['Alice', 'Bob'])
            ->and($result)->toBe($collection);
    });

    it('checks contains with callback returning true when match exists', function (): void {
        $collection = new EntityCollection([makeEntity(1, 'Alice'), makeEntity(2, 'Bob')]);

        expect($collection->contains(fn (Entity $e): bool => $e->name === 'Bob'))->toBeTrue(); // @phpstan-ignore-line
    });

    it('checks contains with callback returning false when no match', function (): void {
        $collection = new EntityCollection([makeEntity(1, 'Alice'), makeEntity(2, 'Bob')]);

        expect(
            $collection->contains(fn (Entity $e): bool => $e->name === 'Charlie'),
        )->toBeFalse(); // @phpstan-ignore-line
    });
});

describe('Property Extraction', function (): void {
    it('plucks a single property from all entities into an array', function (): void {
        $collection = new EntityCollection([makeEntity(1, 'Alice'), makeEntity(2, 'Bob')]);

        expect($collection->pluck('name'))->toBe(['Alice', 'Bob']);
    });

    it('returns a list from pluck when built from an array that is not a list', function (): void {
        $collection = new EntityCollection([7 => makeEntity(1, 'Alice'), 3 => makeEntity(2, 'Bob')]);

        expect($collection->pluck('name'))->toBe(['Alice', 'Bob']);
    });

    it('plucks a property that may be null', function (): void {
        $collection = new EntityCollection([
            makeEntity(1, 'Alice', 'admin'),
            makeEntity(2, 'Bob'),
        ]);

        expect($collection->pluck('role'))->toBe(['admin', null]);
    });
});

describe('Sorting', function (): void {
    it('sorts entities by a property in ascending order', function (): void {
        $alice = makeEntity(2, 'Alice');
        $bob = makeEntity(1, 'Bob');
        $collection = new EntityCollection([$alice, $bob]);

        $sorted = $collection->sortBy('id');

        expect($sorted->pluck('id'))->toBe([1, 2]);
    });

    it('sorts entities in descending order when given SortDirection::Descending', function (): void {
        $alice = makeEntity(1, 'Alice');
        $bob = makeEntity(2, 'Bob');
        $collection = new EntityCollection([$alice, $bob]);

        $sorted = $collection->sortBy('id', SortDirection::Descending);

        expect($sorted->pluck('id'))->toBe([2, 1]);
    });

    it('sorts entities in ascending order when given SortDirection::Ascending', function (): void {
        $alice = makeEntity(2, 'Alice');
        $bob = makeEntity(1, 'Bob');
        $collection = new EntityCollection([$alice, $bob]);

        $sorted = $collection->sortBy('id', SortDirection::Ascending);

        expect($sorted->pluck('id'))->toBe([1, 2]);
    });

    it('rejects a boolean sort direction with a TypeError', function (): void {
        $collection = new EntityCollection([makeEntity(1, 'Alice')]);

        /** @noinspection PhpParamsInspection */
        expect(fn () => $collection->sortBy('id', true))->toThrow(TypeError::class);
    });

    it('sorts entities by the backing value of an enum property ascending', function (): void {
        $sorted = savedCollectionPosts()->sortBy('status');

        expect($sorted->pluck('status'))->toBe([
            CollectionPostStatus::Draft,
            CollectionPostStatus::Draft,
            CollectionPostStatus::Draft,
            CollectionPostStatus::Live,
        ])
            ->and($sorted->pluck('id'))->toBe([1, 3, 4, 2]);
    });

    it('sorts entities by the backing value of an enum property descending', function (): void {
        $sorted = savedCollectionPosts()->sortBy('status', SortDirection::Descending);

        expect($sorted->pluck('status'))->toBe([
            CollectionPostStatus::Live,
            CollectionPostStatus::Draft,
            CollectionPostStatus::Draft,
            CollectionPostStatus::Draft,
        ])
            ->and($sorted->pluck('id'))->toBe([2, 1, 3, 4]);
    });

    it('still sorts entities by a datetime property', function (): void {
        $ten = makeValue(new DateTimeImmutable('2026-01-01 10:00:00 UTC'));
        $tenThirty = makeValue(new DateTimeImmutable('2026-01-01 05:30:00 America/New_York'));
        $nine = makeValue(new DateTimeImmutable('2026-01-01 09:00:00 UTC'));
        $collection = new EntityCollection([$ten, $tenThirty, $nine]);

        expect($collection->sortBy('value')->toArray())->toBe([$nine, $ten, $tenThirty])
            ->and($collection->sortBy('value', SortDirection::Descending)->toArray())->toBe([$tenThirty, $ten, $nine]);
    });

    it('returns a new collection when sorting without modifying original', function (): void {
        $alice = makeEntity(2, 'Alice');
        $bob = makeEntity(1, 'Bob');
        $collection = new EntityCollection([$alice, $bob]);

        $sorted = $collection->sortBy('id');

        expect($sorted)->not->toBe($collection)
            ->and($collection->pluck('id'))->toBe([2, 1]);
    });
});

describe('Grouping & Chunking', function (): void {
    it('groups entities by a property returning collection of collections', function (): void {
        $alice = makeEntity(1, 'Alice', 'admin');
        $bob = makeEntity(2, 'Bob', 'user');
        $charlie = makeEntity(3, 'Charlie', 'admin');
        $collection = new EntityCollection([$alice, $bob, $charlie]);

        $grouped = $collection->groupBy('role');

        expect($grouped)->toBeArray()
            ->and(array_keys($grouped))->toBe(['admin', 'user'])
            ->and($grouped['admin']->toArray())->toBe([$alice, $charlie])
            ->and($grouped['user']->toArray())->toBe([$bob]);
    });

    it('returns a list of collections from chunk', function (): void {
        $collection = new EntityCollection([
            7 => makeEntity(1, 'Alice'),
            3 => makeEntity(2, 'Bob'),
            5 => makeEntity(3, 'Charlie'),
        ]);

        $chunks = $collection->chunk(2);

        expect(array_is_list($chunks))->toBeTrue()
            ->and($chunks)->toHaveCount(2)
            ->and(array_is_list($chunks[0]->toArray()))->toBeTrue()
            ->and(array_is_list($chunks[1]->toArray()))->toBeTrue();
    });

    it('returns integer keys when grouping by an integer property', function (): void {
        $collection = new EntityCollection([
            makeEntity(5, 'Alice'),
            makeEntity(9, 'Bob'),
            makeEntity(5, 'Charlie'),
        ]);

        expect(array_keys($collection->groupBy('id')))->toBe([5, 9]);
    });

    it('groups entities by the backing value of an enum property', function (): void {
        $posts = savedCollectionPosts();

        $grouped = $posts->groupBy('status');

        $priorities = (new EntityCollection([
            makeValue(CollectionPriority::High),
            makeValue(CollectionPriority::Low),
            makeValue(CollectionPriority::High),
        ]))->groupBy('value');

        expect(array_keys($grouped))->toBe(['draft', 'live'])
            ->and($grouped['draft']->pluck('id'))->toBe([1, 3, 4])
            ->and($grouped['live']->pluck('id'))->toBe([2])
            ->and($grouped['draft']->pluck('status'))->toBe([
                CollectionPostStatus::Draft,
                CollectionPostStatus::Draft,
                CollectionPostStatus::Draft,
            ])
            ->and(array_keys($priorities))->toBe([2, 1]);
    });

    it('groups entities by a datetime property', function (): void {
        $first = makeValue(new DateTimeImmutable('2026-01-02 03:04:05'));
        $second = makeValue(new DateTimeImmutable('2026-01-02 03:04:05'));
        $other = makeValue(new DateTimeImmutable('2026-02-03 04:05:06'));

        $grouped = (new EntityCollection([$first, $other, $second]))->groupBy('value');

        expect(array_keys($grouped))->toBe(['2026-01-02 03:04:05', '2026-02-03 04:05:06'])
            ->and($grouped['2026-01-02 03:04:05']->toArray())->toBe([$first, $second])
            ->and($grouped['2026-02-03 04:05:06']->toArray())->toBe([$other]);
    });

    it('names the property when a value cannot be used as a group key', function (): void {
        $objectGroups = fn () => (new EntityCollection([makeValue(new stdClass())]))->groupBy('value');
        $caseGroups = fn () => (new EntityCollection([makeValue(CollectionPlain::One)]))->groupBy('value');

        expect($objectGroups)->toThrow(
            EntityException::class,
            "Property 'value' on entity '" . CollectionValue::class . "' cannot be used as a group key: its value is of type 'stdClass'",
        )
            ->and($caseGroups)->toThrow(
                EntityException::class,
                "its value is of type '" . CollectionPlain::class . "'",
            );
    });

    it('still groups by string, integer, boolean and null values', function (): void {
        $values = ['a', '7', 7, 1.5, true, false, null, ''];

        $grouped = (new EntityCollection(array_map(makeValue(?), $values)))->groupBy('value');

        expect(array_keys($grouped))->toBe(['a', 7, '1.5', 1, ''])
            ->and(array_map(count(...), $grouped))->toBe(['a' => 1, 7 => 2, '1.5' => 1, 1 => 1, '' => 3]);
    });

    it('still groups entities by an object with a string conversion', function (): void {
        $first = makeValue(new SplFileInfo('/a/b'));
        $second = makeValue(new SplFileInfo('/a/b'));

        $grouped = (new EntityCollection([$first, $second]))->groupBy('value');

        expect(array_keys($grouped))->toBe(['/a/b'])
            ->and($grouped['/a/b']->toArray())->toBe([$first, $second]);
    });

    it('chunks entities into collection of collections of given size', function (): void {
        $entities = [makeEntity(1, 'A'), makeEntity(2, 'B'), makeEntity(3, 'C'), makeEntity(4, 'D')];
        $collection = new EntityCollection($entities);

        $chunks = $collection->chunk(2);

        expect($chunks)->toHaveCount(2)
            ->and($chunks[0]->toArray())->toBe([$entities[0], $entities[1]])
            ->and($chunks[1]->toArray())->toBe([$entities[2], $entities[3]]);
    });

    it('handles chunk size larger than collection', function (): void {
        $entities = [makeEntity(1, 'A'), makeEntity(2, 'B')];
        $collection = new EntityCollection($entities);

        $chunks = $collection->chunk(10);

        expect($chunks)->toHaveCount(1)
            ->and($chunks[0]->toArray())->toBe($entities);
    });
});

describe('JSON encoding', function (): void {
    it('encodes a collection as a json list of its entities', function (): void {
        $collection = new EntityCollection([makeEntity(1, 'Alice', 'admin'), makeEntity(2, 'Bob')]);
        $expected = '[{"id":1,"name":"Alice","role":"admin"},{"id":2,"name":"Bob","role":null}]';

        expect(json_encode($collection, JSON_THROW_ON_ERROR))->toBe($expected)
            ->and(JsonEncoder::encode($collection))->toBe($expected);
    });

    it('encodes an empty collection as an empty json list', function (): void {
        $collection = new EntityCollection();

        expect(json_encode($collection, JSON_THROW_ON_ERROR))->toBe('[]')
            ->and(JsonEncoder::encode($collection))->toBe('[]');
    });

    it('encodes a loaded relation inside an entity with its rows and dates', function (): void {
        $comment = new JsonCollectionComment();
        $comment->id = 7;
        $comment->postedAt = new DateTimeImmutable('2026-12-18T09:30:00-05:00');
        $article = new JsonCollectionArticle();
        $article->id = 1;
        $article->comments = [$comment];
        $article->replies = new EntityCollection([$comment]);
        $collection = new EntityCollection([$article]);

        expect(json_encode($collection, JSON_THROW_ON_ERROR))->toBe(
            '[{"id":1,"comments":[{"id":7,"postedAt":{"date":"2026-12-18 09:30:00.000000","timezone_type":1,"timezone":"-05:00"}}],"replies":[{"id":7,"postedAt":{"date":"2026-12-18 09:30:00.000000","timezone_type":1,"timezone":"-05:00"}}]}]',
        )->and(JsonEncoder::encode($collection))->toBe(
            '[{"id":1,"comments":[{"id":7,"postedAt":"2026-12-18T09:30:00-05:00"}],"replies":[{"id":7,"postedAt":"2026-12-18T09:30:00-05:00"}]}]',
        );
    });

    it('leaves a relation that was not loaded out of the json', function (): void {
        $article = new JsonCollectionArticle();
        $article->id = 1;
        $collection = new EntityCollection([$article]);

        expect(json_encode($collection, JSON_THROW_ON_ERROR))->toBe('[{"id":1}]')
            ->and(JsonEncoder::encode($collection))->toBe('[{"id":1}]');
    });

    it('encodes an entity in a collection exactly as the entity on its own', function (): void {
        $account = new JsonCollectionAccount();
        $collection = new EntityCollection([$account]);

        expect(json_encode($collection, JSON_THROW_ON_ERROR))->toBe(
            '[' . json_encode($account, JSON_THROW_ON_ERROR) . ']',
        )
            ->and(JsonEncoder::encode($collection))->toBe('[' . JsonEncoder::encode($account) . ']')
            ->and(json_encode($collection, JSON_THROW_ON_ERROR))->toBe('[{"name":"Alice","token":"sealed"}]');
    });

    it('reports recursion for entities that refer to each other through a collection', function (): void {
        $first = new JsonCollectionFriend();
        $first->id = 1;
        $second = new JsonCollectionFriend();
        $second->id = 2;
        $first->friends = new EntityCollection([$second]);
        $second->friends = new EntityCollection([$first]);
        $collection = new EntityCollection([$first]);

        $codes = [];
        foreach ([
            fn (): string => json_encode($collection, JSON_THROW_ON_ERROR),
            fn (): string => JsonEncoder::encode($collection),
        ] as $encode) {
            try {
                $encode();
            } catch (JsonException $exception) {
                $codes[] = $exception->getCode();
            }
        }

        expect($codes)->toBe([JSON_ERROR_RECURSION, JSON_ERROR_RECURSION]);
    });

    it('keeps the json form of a subclass that already implements JsonSerializable', function (): void {
        $collection = new JsonCollectionSummary([makeEntity(1, 'Alice'), makeEntity(2, 'Bob')]);

        expect(json_encode($collection, JSON_THROW_ON_ERROR))->toBe('{"total":2}')
            ->and(JsonEncoder::encode($collection))->toBe('{"total":2}');
    });
});
