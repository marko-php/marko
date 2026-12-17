<?php

declare(strict_types=1);

namespace Marko\Database\Tests\Repository;

use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Table;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Connection\StatementInterface;
use Marko\Database\Entity\Entity;
use Marko\Database\Entity\EntityHydrator;
use Marko\Database\Entity\EntityMetadataFactory;
use Marko\Database\Exceptions\EntityNotFoundException;
use Marko\Database\Repository\Repository;
use RuntimeException;

#[Table('fof_users')]
class FofUser extends Entity
{
    /** @noinspection PhpUnused */
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    /** @noinspection PhpUnused */
    #[Column]
    public string $email = '';
}

class FofUserRepository extends Repository
{
    protected const string ENTITY_CLASS = FofUser::class;
}

class FofHidingUserRepository extends FofUserRepository
{
    public function findOneBy(
        array $criteria,
    ): ?Entity {
        return null;
    }
}

/**
 * @param array<array<string, mixed>> $rows Rows to return for every query() call
 * @param array<array{sql: string, bindings: array<mixed>}> $queries Reference to the external capture array
 */
function makeFofConnection(
    array $rows,
    array &$queries,
): ConnectionInterface {
    return new class ($rows, $queries) implements ConnectionInterface
    {
        public function __construct(
            private readonly array $rows,
            /** @noinspection PhpPropertyOnlyWrittenInspection - Reference property modifies external variable */
            private array &$queries,
        ) {}

        public function connect(): void {}

        public function disconnect(): void {}

        public function isConnected(): bool
        {
            return true;
        }

        public function query(
            string $sql,
            array $bindings = [],
        ): array {
            $this->queries[] = ['sql' => $sql, 'bindings' => $bindings];

            return $this->rows;
        }

        public function execute(
            string $sql,
            array $bindings = [],
        ): int {
            return 0;
        }

        public function prepare(
            string $sql,
        ): StatementInterface {
            throw new RuntimeException('Not implemented');
        }

        public function lastInsertId(): int
        {
            return 0;
        }

        public function driverName(): string
        {
            return 'sqlite';
        }

        public function supportsReturning(): bool
        {
            return false;
        }

        public function quoteIdentifier(
            string $identifier,
        ): string {
            return '"' . str_replace('"', '""', $identifier) . '"';
        }
    };
}

describe('findOneByOrFail', function (): void {
    it('returns the entity that matches the criteria', function (): void {
        $queries = [];
        $connection = makeFofConnection([['id' => 7, 'email' => 'alice@example.com']], $queries);
        $repo = new FofUserRepository($connection, new EntityMetadataFactory(), new EntityHydrator());

        $entity = $repo->findOneByOrFail(['email' => 'alice@example.com']);

        expect($entity)->toBeInstanceOf(FofUser::class)
            ->and($entity->id)->toBe(7)
            ->and($queries)->toHaveCount(1)
            ->and($queries[0]['bindings'])->toBe(['alice@example.com']);
    });

    it('uses an overridden findOneBy()', function (): void {
        $queries = [];
        $connection = makeFofConnection([['id' => 7, 'email' => 'alice@example.com']], $queries);
        $repo = new FofHidingUserRepository($connection, new EntityMetadataFactory(), new EntityHydrator());

        expect(fn () => $repo->findOneByOrFail(['email' => 'alice@example.com']))
            ->toThrow(EntityNotFoundException::class);
    });

    it('throws EntityNotFoundException when no row matches the criteria', function (): void {
        $queries = [];
        $repo = new FofUserRepository(
            makeFofConnection([], $queries),
            new EntityMetadataFactory(),
            new EntityHydrator(),
        );

        try {
            $repo->findOneByOrFail(['email' => 'ghost@example.com']);
            $exception = null;
        } catch (EntityNotFoundException $caught) {
            $exception = $caught;
        }

        expect($exception)->toBeInstanceOf(EntityNotFoundException::class)
            ->and($exception->getStatusCode())->toBe(404)
            ->and($exception->entityClass)->toBe(FofUser::class)
            ->and($exception->id)->toBeNull()
            ->and($exception->getMessage())->toContain(FofUser::class)
            ->toContain('email')
            ->not->toContain('ghost@example.com')
            ->and($exception->getResponseData())->toBe(['message' => 'Not found.']);
    });
});
