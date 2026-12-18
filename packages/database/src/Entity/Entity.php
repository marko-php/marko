<?php

declare(strict_types=1);

namespace Marko\Database\Entity;

use JsonSerializable;
use Marko\Core\Exceptions\HiddenPropertyException;
use Marko\Core\Support\HiddenProperties;

abstract class Entity implements JsonSerializable
{
    /**
     * The public properties of the entity without the ones marked #[Hidden].
     *
     * @throws HiddenPropertyException
     */
    public function jsonSerialize(): mixed
    {
        return HiddenProperties::omit($this);
    }

    /**
     * Return all companions attached to this entity, keyed by class name.
     *
     * @return array<class-string, Entity>
     */
    public function companions(): array
    {
        return EntityCompanionStorage::instance()->get($this);
    }

    /**
     * Look up a companion by class.
     *
     * @template T of Entity
     * @param class-string<T> $class
     * @return T|null
     */
    public function companion(
        string $class,
    ): ?Entity {
        return EntityCompanionStorage::instance()->get($this)[$class] ?? null;
    }

    /**
     * Attach a companion to this entity (public API for user code).
     *
     * Delegates into the shared EntityCompanionStorage so that companions
     * attached here are visible to any code that reads via the same storage
     * (including EntityHydrator's internal attach).
     */
    public function attachCompanion(
        Entity $companion,
    ): void {
        EntityCompanionStorage::instance()->attach($this, $companion);
    }
}
