<?php

declare(strict_types=1);

namespace Marko\Docs\Exceptions;

use Marko\Core\Exceptions\MarkoException;
use Throwable;

class DocsException extends MarkoException
{
    public static function pageNotFound(
        string $id,
    ): self {
        return new self(
            message: "Documentation page '$id' not found",
            context: 'While retrieving docs page',
            suggestion: 'Check the page ID is correct and a docs driver is installed',
        );
    }

    public static function searchFailed(
        string $reason,
    ): self {
        return new self(
            message: "Documentation search failed: $reason",
            context: 'While performing docs search',
            suggestion: 'Ensure a docs driver is configured and the index has been built',
        );
    }

    public static function indexNotWritable(
        string $path,
        string $reason,
        ?Throwable $previous = null,
    ): self {
        return new self(
            message: "Documentation index location '$path' is not writable: $reason",
            context: 'While building the docs search index',
            suggestion: 'Check the index path exists or can be created and is writable',
            previous: $previous,
        );
    }
}
