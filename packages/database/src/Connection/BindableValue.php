<?php

declare(strict_types=1);

namespace Marko\Database\Connection;

use GMP;
use Stringable;

readonly class BindableValue
{
    /**
     * PDO binds an object by casting it to string. A Stringable object casts by its own rule, and a GMP
     * number casts although it is not Stringable, so both keep working. Any other object (a date, an enum,
     * a closure) would end in PHP's raw Error, so it is refused.
     */
    public static function accepts(
        mixed $value,
    ): bool {
        return !is_object($value)
            || $value instanceof Stringable
            || $value instanceof GMP;
    }
}
