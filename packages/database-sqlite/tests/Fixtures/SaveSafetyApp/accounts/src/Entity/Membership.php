<?php

declare(strict_types=1);

namespace App\SaveSafety\Entity;

use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Table;
use Marko\Database\Entity\Entity;

#[Table('save_safety_memberships')]
class Membership extends Entity
{
    /** @noinspection PhpUnused - Entity property for structural definition */
    #[Column(primaryKey: true)]
    public int $groupId;

    /** @noinspection PhpUnused - Entity property for structural definition */
    #[Column(primaryKey: true)]
    public int $memberId;

    /** @noinspection PhpUnused - Entity property for structural definition */
    #[Column]
    public string $role = 'reader';
}
