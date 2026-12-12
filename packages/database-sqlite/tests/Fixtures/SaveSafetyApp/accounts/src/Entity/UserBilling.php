<?php

declare(strict_types=1);

namespace App\SaveSafety\Entity;

use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Table;
use Marko\Database\Entity\Entity;

#[Table(extends: User::class)]
class UserBilling extends Entity
{
    #[Column]
    public string $plan;

    /** @noinspection PhpUnused - Entity property for structural definition */
    #[Column]
    public ?string $customerId = null;
}
