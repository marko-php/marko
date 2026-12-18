<?php

declare(strict_types=1);

namespace Marko\Database\Entity;

use ArrayIterator;
use BackedEnum;
use Countable;
use DateTimeInterface;
use IteratorAggregate;
use JsonSerializable;
use Marko\Database\Config\DatabaseTimezoneConfig;
use Marko\Database\Exceptions\EntityException;
use SortDirection;
use Stringable;
use Traversable;

/**
 * @template T of Entity
 * @implements IteratorAggregate<int, T>
 */
class EntityCollection implements Countable, IteratorAggregate, JsonSerializable
{
    /**
     * @var list<T>
     */
    private readonly array $entities;

    /**
     * @param array<int, T> $entities
     */
    public function __construct(
        array $entities = [],
    ) {
        $this->entities = array_values($entities);
    }

    public function count(): int
    {
        return count($this->entities);
    }

    public function isEmpty(): bool
    {
        return $this->entities === [];
    }

    /**
     * @return list<T>
     */
    public function toArray(): array
    {
        return $this->entities;
    }

    /**
     * @return list<T>
     */
    public function jsonSerialize(): mixed
    {
        return $this->toArray();
    }

    /**
     * @return Traversable<int, T>
     */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->entities);
    }

    /**
     * @return T|null
     */
    public function first(): ?Entity
    {
        return array_first($this->entities);
    }

    /**
     * @return T|null
     */
    public function last(): ?Entity
    {
        return array_last($this->entities);
    }

    /**
     * @param callable(T): bool $callback
     * @return self<T>
     */
    public function filter(
        callable $callback,
    ): self {
        return new self(array_filter($this->entities, $callback));
    }

    /**
     * @template U
     * @param callable(T): U $callback
     * @return list<U>
     */
    public function map(
        callable $callback,
    ): array {
        return array_map($callback, $this->entities);
    }

    /**
     * @param callable(T): void $callback
     * @return self<T>
     */
    public function each(
        callable $callback,
    ): self {
        foreach ($this->entities as $entity) {
            $callback($entity);
        }

        return $this;
    }

    /**
     * @param callable(T): bool $callback
     */
    public function contains(
        callable $callback,
    ): bool {
        return array_any($this->entities, $callback);
    }

    /**
     * @return list<mixed>
     */
    public function pluck(
        string $property,
    ): array {
        return array_map(fn (Entity $entity): mixed => $entity->$property, $this->entities);
    }

    /**
     * @return self<T>
     */
    public function sortBy(
        string $property,
        SortDirection $direction = SortDirection::Ascending,
    ): self {
        $sorted = $this->entities;
        usort($sorted, function (Entity $a, Entity $b) use ($property, $direction): int {
            $result = $this->comparableValue($a->$property) <=> $this->comparableValue($b->$property);

            return $direction === SortDirection::Descending ? -$result : $result;
        });

        return new self($sorted);
    }

    /**
     * @return array<array-key, self<T>>
     * @throws EntityException
     */
    public function groupBy(
        string $property,
    ): array {
        $groups = [];
        foreach ($this->entities as $entity) {
            $key = $this->groupKey($entity, $property);
            if (!isset($groups[$key])) {
                $groups[$key] = [];
            }

            $groups[$key][] = $entity;
        }

        return array_map(fn (array $group): self => new self($group), $groups);
    }

    /**
     * @return list<self<T>>
     */
    public function chunk(
        int $size,
    ): array {
        $chunks = array_chunk($this->entities, $size);

        return array_map(fn (array $chunk): self => new self($chunk), $chunks);
    }

    /**
     * @throws EntityException
     */
    private function groupKey(
        Entity $entity,
        string $property,
    ): string {
        $value = $this->comparableValue($entity->$property);

        if ($value instanceof DateTimeInterface) {
            return $value->format(DatabaseTimezoneConfig::FORMAT);
        }

        if (
            is_object($value)
            && !$value instanceof Stringable
        ) {
            throw EntityException::invalidGroupKey(
                entityClass: $entity::class,
                property: $property,
                type: get_debug_type($value),
            );
        }

        return (string) $value;
    }

    private function comparableValue(
        mixed $value,
    ): mixed {
        return $value instanceof BackedEnum ? $value->value : $value;
    }
}
