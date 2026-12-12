<?php

declare(strict_types=1);

namespace Marko\Search\Exceptions;

use Marko\Core\Exceptions\MarkoException;
use Marko\Search\Contracts\SearchDriverFactoryInterface;
use Marko\Search\Contracts\SearchInterface;

/**
 * Thrown by the container when a search interface has no binding. For SearchInterface it points to
 * SearchDriverFactoryInterface, because a search driver belongs to one table and one searchable.
 */
class NoDriverException extends MarkoException
{
    /**
     * @param string|null $interface The interface the container failed to resolve; null means SearchInterface.
     */
    public static function noDriverInstalled(
        ?string $interface = null,
    ): self {
        $interface ??= SearchInterface::class;

        if ($interface !== SearchInterface::class) {
            return new self(
                message: "No implementation is bound for $interface.",
                context: "Attempted to resolve $interface, but no module binds it to a concrete class.",
                suggestion: "Bind $interface to an implementation in a module.php 'bindings' array, "
                    . "e.g. $interface::class => YourImplementation::class",
            );
        }

        $factory = SearchDriverFactoryInterface::class;

        return new self(
            message: "No implementation is bound for $interface.",
            context: "Attempted to resolve $interface, but a search driver belongs to one table and one "
                . 'searchable, so marko/search binds no shared one.',
            suggestion: "Inject $factory and call create() with the table name and the searchable. "
                . "An application with one searchable can instead bind $interface in its module.php "
                . 'with a closure that calls the factory.',
        );
    }
}
