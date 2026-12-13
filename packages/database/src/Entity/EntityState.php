<?php

declare(strict_types=1);

namespace Marko\Database\Entity;

/**
 * What one save can change on one entity: its dirty-checking snapshot, and the properties the
 * repository assigns, each as whether it was initialised and its value.
 */
readonly class EntityState
{
    /**
     * @param int $version The version of the snapshot, 0 when there was none or it came from hydration
     * @param array<string, mixed>|null $values The snapshot values, or null when there was no snapshot
     * @param array<string, mixed> $databaseValues
     * @param array<string, array{bool, mixed}> $properties
     */
    public function __construct(
        public int $version,
        public ?array $values,
        public array $databaseValues,
        public array $properties,
    ) {}

    /**
     * This state, as the state before a later save of the same entity, once that save is known.
     *
     * The snapshot stays the older one. A property keeps its older "before" only when the older
     * save left it as the later one found it. Otherwise the application changed it in between, and
     * that change is not to be undone, so the later "before" is taken.
     */
    public function mergedWith(
        self $olderAfter,
        self $newerBefore,
    ): self {
        $properties = [];

        foreach ($this->properties as $name => $before) {
            $properties[$name] = $olderAfter->properties[$name] === $newerBefore->properties[$name]
                ? $before
                : $newerBefore->properties[$name];
        }

        return new self($this->version, $this->values, $this->databaseValues, $properties);
    }
}
