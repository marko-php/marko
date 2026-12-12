<?php

declare(strict_types=1);

namespace App\SaveSafety\Repository;

use App\SaveSafety\Entity\Secret;
use Marko\Database\Repository\Repository;

/**
 * @extends Repository<Secret>
 */
class SecretRepository extends Repository
{
    protected const string ENTITY_CLASS = Secret::class;
}
