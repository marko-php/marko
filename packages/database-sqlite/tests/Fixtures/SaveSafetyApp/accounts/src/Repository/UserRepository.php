<?php

declare(strict_types=1);

namespace App\SaveSafety\Repository;

use App\SaveSafety\Entity\User;
use Marko\Database\Repository\Repository;

/**
 * @extends Repository<User>
 */
class UserRepository extends Repository
{
    protected const string ENTITY_CLASS = User::class;
}
