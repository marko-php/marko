<?php

declare(strict_types=1);

namespace App\SaveSafety\Entity;

use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Table;
use Marko\Database\Entity\Entity;

#[Table('save_safety_posts')]
class Post extends Entity
{
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    #[Column]
    public string $title;

    /** @noinspection PhpUnused - Entity property for structural definition */
    #[Column]
    public string $status = 'draft';
}
