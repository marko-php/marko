<?php

declare(strict_types=1);

namespace Marko\Database\PgSql\Tests\Fixtures\Variant;

use Marko\Database\Query\QueryBuilderInterface;
use SortDirection;

class VariantQueryBuilder implements QueryBuilderInterface
{
    public function table(
        string $table,
        ?string $alias = null,
    ): static {
        return $this;
    }

    public function select(
        string ...$columns,
    ): static {
        return $this;
    }

    public function selectRaw(
        string $expression,
        array $bindings = [],
    ): static {
        return $this;
    }

    public function distinct(): static
    {
        return $this;
    }

    public function where(
        string $column,
        string $operator,
        mixed $value,
    ): static {
        return $this;
    }

    public function whereIn(
        string $column,
        array $values,
    ): static {
        return $this;
    }

    public function whereNull(
        string $column,
    ): static {
        return $this;
    }

    public function whereNotNull(
        string $column,
    ): static {
        return $this;
    }

    public function whereJsonContains(
        string $path,
        mixed $value,
    ): static {
        return $this;
    }

    public function whereJsonExists(
        string $path,
    ): static {
        return $this;
    }

    public function whereJsonMissing(
        string $path,
    ): static {
        return $this;
    }

    public function whereNotIn(
        string $column,
        array $values,
    ): static {
        return $this;
    }

    public function whereColumn(
        string $first,
        string $operator,
        string $second,
    ): static {
        return $this;
    }

    public function whereExists(
        callable|QueryBuilderInterface $subquery,
    ): static {
        return $this;
    }

    public function whereNotExists(
        callable|QueryBuilderInterface $subquery,
    ): static {
        return $this;
    }

    public function orWhere(
        string $column,
        string $operator,
        mixed $value,
    ): static {
        return $this;
    }

    public function whereRaw(
        string $expression,
        array $bindings = [],
    ): static {
        return $this;
    }

    public function join(
        string $table,
        string $first,
        string $operator,
        string $second,
    ): static {
        return $this;
    }

    public function leftJoin(
        string $table,
        string $first,
        string $operator,
        string $second,
    ): static {
        return $this;
    }

    public function rightJoin(
        string $table,
        string $first,
        string $operator,
        string $second,
    ): static {
        return $this;
    }

    public function groupBy(
        string ...$columns,
    ): static {
        return $this;
    }

    public function having(
        string $expression,
        array $bindings = [],
    ): static {
        return $this;
    }

    public function orderBy(
        string $column,
        SortDirection $direction = SortDirection::Ascending,
    ): static {
        return $this;
    }

    public function orderByRaw(
        string $expression,
        SortDirection $direction = SortDirection::Ascending,
    ): static {
        return $this;
    }

    public function limit(
        int $limit,
    ): static {
        return $this;
    }

    public function offset(
        int $offset,
    ): static {
        return $this;
    }

    public function union(
        QueryBuilderInterface $other,
    ): static {
        return $this;
    }

    public function unionAll(
        QueryBuilderInterface $other,
    ): static {
        return $this;
    }

    public function getColumnCount(): int
    {
        return 0;
    }

    public function compileSubquery(
        array &$bindings,
    ): string {
        return '';
    }

    public function get(): array
    {
        return [];
    }

    public function first(): ?array
    {
        return null;
    }

    public function insert(
        array $data,
        ?string $primaryKey = null,
    ): int {
        return 0;
    }

    public function update(
        array $data,
    ): int {
        return 0;
    }

    public function updateReturning(
        array $data,
        array $columns,
    ): array {
        return [];
    }

    public function increment(
        string $column,
        int|float $amount = 1,
    ): int {
        return 0;
    }

    public function delete(): int
    {
        return 0;
    }

    public function count(
        ?string $column = null,
    ): int {
        return 0;
    }

    public function min(
        string $column,
    ): int|float|null {
        return null;
    }

    public function max(
        string $column,
    ): int|float|null {
        return null;
    }

    public function sum(
        string $column,
    ): int|float|null {
        return null;
    }

    public function avg(
        string $column,
    ): int|float|null {
        return null;
    }

    public function raw(
        string $sql,
        array $bindings = [],
    ): array {
        return [];
    }

    public function lockForUpdate(): static
    {
        return $this;
    }

    public function sharedLock(): static
    {
        return $this;
    }

    public function skipLocked(): static
    {
        return $this;
    }

    public function noWait(): static
    {
        return $this;
    }

    public function upsert(
        array $rows,
        array $uniqueBy,
        ?array $update = null,
    ): int {
        return count($rows);
    }
}
