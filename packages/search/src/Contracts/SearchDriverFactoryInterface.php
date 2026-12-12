<?php

declare(strict_types=1);

namespace Marko\Search\Contracts;

/**
 * Creates a search driver for one table and one searchable.
 *
 * A search driver belongs to one table and one searchable, so there is no shared SearchInterface to inject.
 * Inject this factory instead and call create().
 */
interface SearchDriverFactoryInterface
{
    public function create(
        string $tableName,
        SearchableInterface $searchable,
    ): SearchInterface;
}
