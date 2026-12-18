<?php

declare(strict_types=1);

namespace Marko\Database\Repository;

use Marko\Database\Entity\Entity;

/**
 * @template TEntity of Entity
 * @extends EntityQueriesInterface<TEntity>
 * @extends EntityCommandsInterface<TEntity>
 */
interface RepositoryInterface extends EntityQueriesInterface, EntityCommandsInterface {}
