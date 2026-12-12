<?php

declare(strict_types=1);

namespace App\SaveSafety\Entity;

use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Table;
use Marko\Database\Entity\Entity;

#[Table(extends: User::class)]
class UserSettings extends Entity
{
    #[Column]
    public string $theme = 'light';
}
