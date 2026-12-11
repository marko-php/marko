<?php

declare(strict_types=1);

namespace Marko\Database\Query;

use SortDirection;

/**
 * Maps a SortDirection case to its SQL keyword.
 *
 * SortDirection is not a backed enum, so the SQL spelling lives here, in one place.
 */
class SortDirectionConverter
{
    public static function toSql(
        SortDirection $direction,
    ): string {
        return match ($direction) {
            SortDirection::Ascending => 'ASC',
            SortDirection::Descending => 'DESC',
        };
    }
}
