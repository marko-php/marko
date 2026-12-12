<?php

declare(strict_types=1);

namespace App\SaveSafety\Entity;

use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Encrypted;
use Marko\Database\Attributes\Table;
use Marko\Database\Entity\Entity;

#[Table('save_safety_secrets')]
class Secret extends Entity
{
    /** @noinspection PhpUnused - Entity property for structural definition */
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    #[Column]
    public string $label;

    /** @noinspection PhpUnused - Entity property for structural definition */
    #[Column(default: 'unset')]
    #[Encrypted]
    public string $value;
}
