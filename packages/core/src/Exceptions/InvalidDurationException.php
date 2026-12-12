<?php

declare(strict_types=1);

namespace Marko\Core\Exceptions;

class InvalidDurationException extends MarkoException
{
    public static function negative(
        string $source,
        int $value,
        string $unit,
    ): self {
        return new self(
            message: "Invalid duration for '$source': $value $unit is negative",
            context: "While reading the duration from '$source'",
            suggestion: "Use a value of 0 or more $unit",
        );
    }

    public static function outOfRange(
        string $source,
        int $value,
        string $unit,
    ): self {
        return new self(
            message: "Invalid duration for '$source': $value $unit is beyond the longest representable duration",
            context: "While reading the duration from '$source'",
            suggestion: 'Use a smaller value; the longest duration is 9223372035 seconds',
        );
    }

    public static function negativeDuration(
        string $operation,
    ): self {
        return new self(
            message: "Cannot call $operation on a negative duration",
            context: "While converting a duration with $operation",
            suggestion: 'Pass a duration of zero or more; check the sign of the value before converting',
        );
    }
}
