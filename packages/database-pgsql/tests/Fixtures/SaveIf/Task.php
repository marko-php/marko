<?php

declare(strict_types=1);

namespace Marko\Database\PgSql\Tests\Fixtures\SaveIf;

use DateTimeImmutable;
use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Table;
use Marko\Database\Attributes\Timestamps;
use Marko\Database\Entity\Entity;

#[Table('save_if_tasks')]
#[Timestamps]
class Task extends Entity
{
    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(length: 20)]
    public string $status = 'queued';

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(length: 20)]
    public ?string $claimedBy = null;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column]
    public DateTimeImmutable $createdAt;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column]
    public DateTimeImmutable $updatedAt;
}
