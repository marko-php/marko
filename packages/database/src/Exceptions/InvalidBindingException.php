<?php

declare(strict_types=1);

namespace Marko\Database\Exceptions;

use Marko\Core\Exceptions\MarkoException;
use UnitEnum;

/**
 * Exception thrown when a value cannot be bound to a query.
 */
class InvalidBindingException extends MarkoException
{
    /**
     * @param string|int $parameter The column, or the name or position of the binding
     */
    public static function pureEnum(
        string|int $parameter,
        UnitEnum $value,
    ): self {
        $enum = $value::class;

        return new self(
            message: "Cannot bind the enum case $enum::$value->name for '$parameter': $enum has no backing value",
            context: "While binding a value for '$parameter'",
            suggestion: "Use a backed enum, or pass the case name ('$value->name')",
        );
    }
}
