<?php

declare(strict_types=1);

namespace Marko\Database\Repository;

use Marko\Database\Entity\Entity;
use Marko\Database\Entity\EntityCollection;
use Marko\Database\Exceptions\EntityException;
use Marko\Database\Exceptions\EntityNotFoundException;
use Marko\Database\Exceptions\RepositoryException;

/**
 * @template TEntity of Entity
 */
interface EntityQueriesInterface
{
    /**
     * Find an entity by its primary key.
     *
     * @return TEntity|null The entity or null if not found
     */
    public function find(int|string $id): ?Entity;

    /**
     * Find an entity by its primary key or throw an exception.
     *
     * @return TEntity The entity
     * @throws EntityNotFoundException When entity is not found
     */
    public function findOrFail(int|string $id): Entity;

    /**
     * Find all entities in the repository.
     *
     * @return EntityCollection<TEntity> All entities
     */
    public function findAll(): EntityCollection;

    /**
     * Find entities matching the given criteria.
     *
     * The criteria must not be empty and no value may be null: `= NULL` matches no row. To find rows without a
     * value, use `Repository::query()->whereNull()`.
     *
     * @param array<string, mixed> $criteria Pairs to match, keyed by property name or its column name
     * @return EntityCollection<TEntity> Matching entities
     *
     * @throws EntityException|RepositoryException
     */
    public function findBy(array $criteria): EntityCollection;

    /**
     * Find a single entity matching the given criteria.
     *
     * The criteria must not be empty and no value may be null: `= NULL` matches no row. To find rows without a
     * value, use `Repository::query()->whereNull()`.
     *
     * @param array<string, mixed> $criteria Pairs to match, keyed by property name or its column name
     * @return TEntity|null The entity or null if not found
     *
     * @throws EntityException|RepositoryException
     */
    public function findOneBy(array $criteria): ?Entity;

    /**
     * Check if any entity matches the given criteria.
     *
     * The criteria must not be empty and no value may be null: `= NULL` matches no row. To find rows without a
     * value, use `Repository::query()->whereNull()`.
     *
     * @param array<string, mixed> $criteria Pairs to match, keyed by property name or its column name
     *
     * @throws EntityException|RepositoryException
     */
    public function existsBy(array $criteria): bool;
}
