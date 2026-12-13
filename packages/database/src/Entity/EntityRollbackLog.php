<?php

declare(strict_types=1);

namespace Marko\Database\Entity;

use WeakMap;

/**
 * The entities saved in one transaction level, with their state before and after the save, so a
 * rollback of the level can put them back.
 *
 * Entities are held weakly and no entry references its entity, so a logged entity can still be
 * garbage collected.
 */
class EntityRollbackLog
{
    /**
     * One entry per entity and hydrator: repositories built by hand can each have their own.
     *
     * @var WeakMap<Entity, array<int, array{EntityHydrator, EntityState, EntityState}>>
     */
    private WeakMap $entries;

    public function __construct()
    {
        $this->entries = new WeakMap();
    }

    public function record(
        EntityHydrator $hydrator,
        Entity $entity,
        EntityState $before,
        EntityState $after,
    ): void {
        $key = spl_object_id($hydrator);
        $earlier = $this->entries[$entity][$key] ?? null;
        $entries = $this->entries[$entity] ?? [];

        $entries[$key] = [
            $hydrator,
            $earlier === null
                ? $before
                : $earlier[1]->mergedWith($earlier[2], $before),
            $after,
        ];

        $this->entries[$entity] = $entries;
    }

    /**
     * Take over the entries of an inner level that was released: its saves are now part of this one.
     */
    public function absorb(
        self $inner,
    ): void {
        foreach ($inner->entries as $entity => $entries) {
            foreach ($entries as [$hydrator, $before, $after]) {
                $this->record($hydrator, $entity, $before, $after);
            }
        }
    }

    /**
     * Put every logged entity back in the state it had before its first save, and forget them.
     */
    public function restore(): void
    {
        foreach ($this->entries as $entity => $entries) {
            foreach ($entries as [$hydrator, $before, $after]) {
                $hydrator->restoreState($entity, $before, $after);
            }
        }

        $this->entries = new WeakMap();
    }
}
