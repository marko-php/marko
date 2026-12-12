<?php

declare(strict_types=1);

namespace App\SaveSafety\Entity;

use DateTimeImmutable;
use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Table;
use Marko\Database\Entity\Entity;

#[Table('save_safety_comments')]
class Comment extends Entity
{
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    #[Column]
    public string $body;

    #[Column(type: 'timestamp', default: 'CURRENT_TIMESTAMP')]
    public DateTimeImmutable $createdAt;
}
