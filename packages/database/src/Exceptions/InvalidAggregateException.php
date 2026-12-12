<?php

declare(strict_types=1);

namespace Marko\Database\Exceptions;

use Marko\Core\Exceptions\MarkoException;

/**
 * Exception thrown when an aggregate (count(), sum(), avg(), min(), max()) is called on a query with a part it cannot honour.
 */
class InvalidAggregateException extends MarkoException
{
    public static function cannotCombine(
        string $aggregate,
        string $clause,
    ): self {
        return new self(
            message: "$aggregate cannot be combined with $clause",
            context: "The query called $clause, which the aggregate would ignore and so return a wrong result",
            suggestion: "Call the aggregate before adding $clause, count in SQL with raw('SELECT COUNT(DISTINCT column) AS total FROM table'), or count the rows of get()",
        );
    }
}
