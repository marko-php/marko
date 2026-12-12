<?php

declare(strict_types=1);

namespace App\SaveSafety\Repository;

use App\SaveSafety\Entity\Membership;
use Marko\Database\Repository\Repository;

/**
 * @extends Repository<Membership>
 */
class MembershipRepository extends Repository
{
    protected const string ENTITY_CLASS = Membership::class;
}
