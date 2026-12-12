<?php

declare(strict_types=1);

namespace App\InferredTypes\Repository;

use App\InferredTypes\Entity\Item;
use Marko\Database\Repository\Repository;

/**
 * @extends Repository<Item>
 */
class ItemRepository extends Repository
{
    protected const string ENTITY_CLASS = Item::class;
}
