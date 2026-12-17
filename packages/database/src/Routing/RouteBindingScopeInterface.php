<?php

declare(strict_types=1);

namespace Marko\Database\Routing;

use Marko\Database\Entity\Entity;
use Marko\Routing\Http\Request;

/**
 * Decides whether a request may have an entity that #[BindEntity] found.
 */
interface RouteBindingScopeInterface
{
    /**
     * Whether this request may have the entity. False answers 404, as if it did not exist.
     *
     * Return false instead of throwing, also for a guest: an exception tells the client that the entity exists.
     */
    public function allows(
        Entity $entity,
        Request $request,
    ): bool;
}
