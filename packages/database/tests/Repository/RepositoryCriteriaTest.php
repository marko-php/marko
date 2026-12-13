<?php

declare(strict_types=1);

namespace Marko\Database\Tests\Repository;

use DateTimeImmutable;
use LogicException;
use Marko\Core\Container\Container;
use Marko\Database\Attributes\Cast;
use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Encrypted;
use Marko\Database\Attributes\Table;
use Marko\Database\Entity\Cast\CastInterface;
use Marko\Database\Entity\Cast\CastResolver;
use Marko\Database\Entity\Entity;
use Marko\Database\Entity\EntityCollection;
use Marko\Database\Entity\EntityHydrator;
use Marko\Database\Entity\EntityMetadataFactory;
use Marko\Database\Entity\PropertyMetadata;
use Marko\Database\Exceptions\EntityException;
use Marko\Database\Exceptions\RepositoryException;
use Marko\Database\Repository\Repository;
use Marko\Database\Tests\Entity\Cast\Fixtures\RecordingSqliteConnection;
use Marko\Encryption\Contracts\EncryptorInterface;
use Marko\Testing\Fake\FakeEncryptor;

class BlankToNullCriteriaCast implements CastInterface
{
    public function toPhp(
        mixed $value,
        PropertyMetadata $meta,
    ): mixed {
        return $value;
    }

    public function toDatabase(
        mixed $value,
        PropertyMetadata $meta,
    ): mixed {
        return $value === '' ? null : $value;
    }
}

#[Table('criteria_probes')]
class CriteriaProbe extends Entity
{
    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column]
    public string $title = '';

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column]
    public ?string $note = null;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column]
    public ?string $resetToken = null;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column]
    #[Cast(BlankToNullCriteriaCast::class)]
    public ?string $code = null;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column]
    #[Encrypted]
    public ?string $secret = null;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column]
    #[Encrypted]
    public ?string $apiToken = null;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column]
    public ?DateTimeImmutable $publishedAt = null;
}

/**
 * @extends Repository<CriteriaProbe>
 */
class CriteriaProbeRepository extends Repository
{
    protected const string ENTITY_CLASS = CriteriaProbe::class;
}

#[Table('criteria_swaps')]
class CriteriaSwap extends Entity
{
    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(name: 'title')]
    #[Encrypted]
    public string $label = '';

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(name: 'heading')]
    public string $title = '';
}

/**
 * @extends Repository<CriteriaSwap>
 */
class CriteriaSwapRepository extends Repository
{
    protected const string ENTITY_CLASS = CriteriaSwap::class;
}

function criteriaProbeConnection(): RecordingSqliteConnection
{
    $connection = new RecordingSqliteConnection();
    $connection->createTable(
        'CREATE TABLE criteria_probes (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT, note TEXT, '
        . 'reset_token TEXT, code TEXT, secret TEXT, api_token TEXT, published_at TEXT)',
    );

    foreach (['First', 'Second', 'Third'] as $title) {
        $connection->execute('INSERT INTO criteria_probes (title) VALUES (?)', [$title]);
    }

    return $connection;
}

function criteriaProbeRepository(
    ?RecordingSqliteConnection $connection = null,
): CriteriaProbeRepository {
    $container = new Container();
    $container->instance(EncryptorInterface::class, new FakeEncryptor());
    $metadataFactory = new EntityMetadataFactory($container);
    $hydrator = new EntityHydrator($metadataFactory, new CastResolver($container));

    return new CriteriaProbeRepository($connection ?? criteriaProbeConnection(), $metadataFactory, $hydrator);
}

/**
 * Call a criteria method and return the RepositoryException it throws.
 *
 * @param array<string|int, mixed> $criteria
 */
function criteriaFailure(
    string $method,
    array $criteria,
): RepositoryException {
    try {
        criteriaProbeRepository()->{$method}($criteria);
    } catch (RepositoryException $exception) {
        return $exception;
    }

    throw new LogicException("$method() did not throw");
}

/**
 * Count the rows a criteria method finds, whatever it returns.
 *
 * @param Repository<Entity> $repository
 * @param array<string|int, mixed> $criteria
 */
function criteriaHits(
    Repository $repository,
    string $method,
    array $criteria,
): int {
    $result = $repository->{$method}($criteria);

    return match (true) {
        $result instanceof EntityCollection => count($result),
        is_bool($result) => (int) $result,
        default => $result === null ? 0 : 1,
    };
}

it('throws and names the property when a findBy criterion is null', function (string $method): void {
    expect(criteriaFailure($method, ['note' => null])->getMessage())
        ->toContain('note')
        ->toContain("$method()")
        ->and(criteriaFailure($method, ['title' => 'First', 'note' => null]))->toBeInstanceOf(
            RepositoryException::class,
        )
        ->and(criteriaFailure($method, [null]))->toBeInstanceOf(RepositoryException::class);
})->with(['findBy', 'findOneBy', 'existsBy']);

it('suggests whereNull in the exception for a null criterion', function (): void {
    $byProperty = criteriaFailure('findOneBy', ['resetToken' => null]);
    $byColumn = criteriaFailure('findOneBy', ['reset_token' => null]);

    expect($byProperty->getMessage())
        ->toContain('resetToken')
        ->and($byProperty->getSuggestion())->toContain("whereNull('reset_token')")
        ->and($byColumn->getSuggestion())->toContain("whereNull('reset_token')");
});

it('throws when a cast turns a criterion into null', function (string $method): void {
    $repository = criteriaProbeRepository();

    expect(fn () => $repository->{$method}(['code' => '']))
        ->toThrow(RepositoryException::class, 'code');
})->with(['findBy', 'findOneBy', 'existsBy']);

it('throws when the criteria are empty', function (string $method): void {
    $exception = criteriaFailure($method, []);

    expect($exception->getMessage())->toContain("$method()")
        ->and($exception->getSuggestion())
        ->toContain('findAll()')
        ->toContain('count()');
})->with(['findBy', 'findOneBy', 'existsBy']);

it('still matches several criteria together', function (): void {
    $connection = criteriaProbeConnection();
    $connection->execute("UPDATE criteria_probes SET note = 'shared' WHERE title IN ('First', 'Second')");
    $repository = criteriaProbeRepository($connection);
    $criteria = ['title' => 'Second', 'note' => 'shared'];

    expect($repository->findBy($criteria))->toHaveCount(1)
        ->and($repository->findBy($criteria)->first()->title)->toBe('Second')
        ->and($repository->findOneBy($criteria)?->id)->toBe(2)
        ->and($repository->existsBy($criteria))->toBeTrue()
        ->and($repository->existsBy(['title' => 'Third', 'note' => 'shared']))->toBeFalse()
        ->and($repository->existsBy(['note' => '']))->toBeFalse();
});

it('still rejects an encrypted property', function (string $method): void {
    $repository = criteriaProbeRepository();

    expect(fn () => $repository->{$method}(['secret' => 'x']))
        ->toThrow(EntityException::class)
        ->and(fn () => $repository->{$method}(['secret' => null]))
        ->toThrow(EntityException::class);
})->with(['findBy', 'findOneBy', 'existsBy']);

it('refuses an encrypted property named by its column', function (string $method): void {
    $repository = criteriaProbeRepository();
    $probe = new CriteriaProbe();
    $probe->title = 'Tokened';
    $probe->apiToken = 'token-1';
    $repository->save($probe);

    expect(fn () => $repository->{$method}(['api_token' => 'token-1']))
        ->toThrow(EntityException::class, 'apiToken');
})->with(['findBy', 'findOneBy', 'existsBy']);

it('casts a criterion named by its column', function (string $method): void {
    $repository = criteriaProbeRepository();
    $probe = new CriteriaProbe();
    $probe->title = 'Dated';
    $probe->publishedAt = new DateTimeImmutable('2026-01-02 03:04:05');
    $repository->save($probe);
    $date = new DateTimeImmutable('2026-01-02 03:04:05');

    expect(criteriaHits($repository, $method, ['publishedAt' => $date]))->toBe(1)
        ->and(criteriaHits($repository, $method, ['published_at' => $date]))->toBe(1)
        ->and(criteriaHits($repository, $method, ['published_at' => new DateTimeImmutable('2025-05-05 05:05:05')]))
        ->toBe(0);
})->with(['findBy', 'findOneBy', 'existsBy']);

it('prefers a property name over a column name', function (string $method): void {
    $connection = new RecordingSqliteConnection();
    $connection->createTable(
        'CREATE TABLE criteria_swaps (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT, heading TEXT)',
    );
    $encryptor = new FakeEncryptor();
    $connection->execute(
        "INSERT INTO criteria_swaps (title, heading) VALUES (?, 'Shown')",
        [$encryptor->encrypt('hidden', 'criteria_swaps.title')],
    );
    $container = new Container();
    $container->instance(EncryptorInterface::class, $encryptor);
    $metadataFactory = new EntityMetadataFactory($container);
    $repository = new CriteriaSwapRepository(
        $connection,
        $metadataFactory,
        new EntityHydrator($metadataFactory, new CastResolver($container)),
    );

    expect(criteriaHits($repository, $method, ['title' => 'Shown']))->toBe(1);
})->with(['findBy', 'findOneBy', 'existsBy']);
