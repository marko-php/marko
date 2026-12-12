<?php

declare(strict_types=1);

namespace Marko\Scheduler\Exceptions;

use Marko\Core\Exceptions\MarkoException;

class InvalidCronExpressionException extends MarkoException
{
    public static function wrongFieldCount(
        string $expression,
        int $actual,
    ): self {
        return new self(
            message: "Cron expression '$expression' has $actual field(s) but exactly 5 are required.",
            context: "While parsing cron expression '$expression'",
            suggestion: 'A valid cron expression has five space-separated fields: minute hour day-of-month month day-of-week (e.g. "0 * * * *").',
        );
    }

    public static function unparseableField(
        string $field,
        string $expression,
    ): self {
        return new self(
            message: "Cron expression field '$field' in '$expression' cannot be parsed.",
            context: "While parsing cron expression '$expression'",
            suggestion: 'Each field must be *, a number, a range (a-b), a step (*/n or a-b/n), or a comma-separated list of those forms.',
        );
    }

    public static function valueOutOfRange(
        string $fieldName,
        string $value,
        int $minimum,
        int $maximum,
        string $expression,
    ): self {
        return new self(
            message: "Cron expression value '$value' in the $fieldName field of '$expression' is outside the allowed range $minimum-$maximum.",
            context: "While parsing cron expression '$expression'",
            suggestion: "Use a $fieldName value from $minimum to $maximum.",
        );
    }

    public static function descendingRange(
        string $range,
        string $expression,
    ): self {
        return new self(
            message: "Cron expression range '$range' in '$expression' runs from a higher value to a lower one.",
            context: "While parsing cron expression '$expression'",
            suggestion: "Write the lower value first. To wrap around the end of the field, join two ranges with a comma, for example '22-23,0-5'.",
        );
    }

    public static function invalidStep(
        string $part,
        string $expression,
    ): self {
        return new self(
            message: "Cron expression step '$part' in '$expression' is below 1.",
            context: "While parsing cron expression '$expression'",
            suggestion: 'The step after the slash must be 1 or more, for example */5.',
        );
    }
}
