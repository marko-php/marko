<?php

declare(strict_types=1);

namespace Marko\Database\Exceptions;

use Throwable;

/**
 * An UPDATE of an entity matched no row, because the row is gone.
 *
 * Not an HTTP exception: a lost write is a server-side fault, not a 404.
 */
class EntityRowMissingException extends RepositoryException
{
    /**
     * @param class-string $entityClass
     */
    public function __construct(
        public readonly string $entityClass,
        public readonly int|string $id,
        string $message,
        string $context = '',
        string $suggestion = '',
        ?Throwable $previous = null,
    ) {
        parent::__construct(
            message: $message,
            context: $context,
            suggestion: $suggestion,
            previous: $previous,
        );
    }
}
