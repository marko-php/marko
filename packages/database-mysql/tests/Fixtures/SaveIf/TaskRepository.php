<?php

declare(strict_types=1);

namespace Marko\Database\MySql\Tests\Fixtures\SaveIf;

use DateTimeImmutable;
use DateTimeZone;
use Marko\Database\MySql\Tests\Fixtures\SharedConnection\InspectableRepository;

/**
 * A clock fixed at 2026-10-05 12:00:00 UTC, so that two sessions bind the same updated-at.
 *
 * @extends InspectableRepository<Task>
 */
class TaskRepository extends InspectableRepository
{
    protected const string ENTITY_CLASS = Task::class;

    protected function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-10-05 12:00:00', new DateTimeZone('UTC'));
    }
}
