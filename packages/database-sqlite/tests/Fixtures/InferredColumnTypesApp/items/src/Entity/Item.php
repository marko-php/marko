<?php

declare(strict_types=1);

namespace App\InferredTypes\Entity;

use App\InferredTypes\Level;
use DateTimeImmutable;
use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Table;
use Marko\Database\Entity\Entity;

#[Table('inferred_items')]
class Item extends Entity
{
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    #[Column]
    public ?DateTimeImmutable $startsAt = null;

    #[Column]
    public Level $level = Level::Low;
}
