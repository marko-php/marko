<?php

declare(strict_types=1);

namespace Marko\Database\Schema;

readonly class Table
{
    /**
     * @param array<Column> $columns
     * @param array<Index> $indexes
     * @param array<ForeignKey> $foreignKeys
     * @param list<string> $unmanagedIndexes Index names (or fnmatch patterns) the entity diff never drops
     */
    public function __construct(
        public string $name,
        public array $columns = [],
        public array $indexes = [],
        public array $foreignKeys = [],
        public array $unmanagedIndexes = [],
    ) {}

    public function withColumn(
        Column $column,
    ): self {
        return new self(
            name: $this->name,
            columns: [...$this->columns, $column],
            indexes: $this->indexes,
            foreignKeys: $this->foreignKeys,
            unmanagedIndexes: $this->unmanagedIndexes,
        );
    }

    public function withIndex(
        Index $index,
    ): self {
        return new self(
            name: $this->name,
            columns: $this->columns,
            indexes: [...$this->indexes, $index],
            foreignKeys: $this->foreignKeys,
            unmanagedIndexes: $this->unmanagedIndexes,
        );
    }

    public function withForeignKey(
        ForeignKey $foreignKey,
    ): self {
        return new self(
            name: $this->name,
            columns: $this->columns,
            indexes: $this->indexes,
            foreignKeys: [...$this->foreignKeys, $foreignKey],
            unmanagedIndexes: $this->unmanagedIndexes,
        );
    }

    /**
     * @param list<string> $unmanagedIndexes
     */
    public function withUnmanagedIndexes(
        array $unmanagedIndexes,
    ): self {
        return new self(
            name: $this->name,
            columns: $this->columns,
            indexes: $this->indexes,
            foreignKeys: $this->foreignKeys,
            unmanagedIndexes: array_values(array_unique([...$this->unmanagedIndexes, ...$unmanagedIndexes])),
        );
    }

    public function equals(
        self $other,
    ): bool {
        if ($this->name !== $other->name) {
            return false;
        }

        if (count($this->columns) !== count($other->columns)) {
            return false;
        }

        if (array_any($this->columns, fn ($column, $i): bool => !$column->equals($other->columns[$i]))) {
            return false;
        }

        if (count($this->indexes) !== count($other->indexes)) {
            return false;
        }

        if (array_any($this->indexes, fn ($index, $i): bool => !$index->equals($other->indexes[$i]))) {
            return false;
        }

        if (count($this->foreignKeys) !== count($other->foreignKeys)) {
            return false;
        }

        if (array_any(
            $this->foreignKeys,
            fn ($foreignKey, $i): bool => !$foreignKey->equals($other->foreignKeys[$i]),
        )) {
            return false;
        }

        return true;
    }
}
