<?php

declare(strict_types=1);

namespace Marko\Scheduler;

use DateTimeInterface;
use Marko\Scheduler\Exceptions\InvalidCronExpressionException;

class CronExpression
{
    /** The five fields in order: name, lowest value, highest value. */
    private const array FIELDS = [
        ['minute', 0, 59],
        ['hour', 0, 23],
        ['day-of-month', 1, 31],
        ['month', 1, 12],
        ['day-of-week', 0, 7],
    ];

    /** One part of a field: * or n or a-b, with an optional /n step. */
    private const string PART_PATTERN = '/\A(\*|\d+-\d+|\d+)(?:\/(\d+))?\z/D';

    /** Larger than every field's range and every step, so a long digit string stays out of range. */
    private const int OVERSIZED_NUMBER = 100;

    /**
     * @throws InvalidCronExpressionException
     */
    public static function validate(
        string $expression,
    ): void {
        $parts = explode(' ', trim($expression));

        if (count($parts) !== 5) {
            throw InvalidCronExpressionException::wrongFieldCount(expression: $expression, actual: count($parts));
        }

        foreach ($parts as $position => $field) {
            [$name, $minimum, $maximum] = self::FIELDS[$position];

            foreach (explode(',', $field) as $part) {
                self::assertPartValid($part, $name, $minimum, $maximum, $expression);
            }
        }
    }

    /**
     * @throws InvalidCronExpressionException
     */
    public static function matches(
        string $expression,
        DateTimeInterface $time,
    ): bool {
        self::validate($expression);

        [$minute, $hour, $dayOfMonth, $month, $dayOfWeek] = explode(' ', trim($expression));

        if (!self::matchField($minute, (int) $time->format('i'))) {
            return false;
        }

        if (!self::matchField($hour, (int) $time->format('G'))) {
            return false;
        }

        if (!self::matchField($month, (int) $time->format('n'), 1)) {
            return false;
        }

        // Standard cron OR semantics: when BOTH DOM and DOW are restricted (not *)
        // the day matches if EITHER matches; when one is *, only the other is checked.
        $domRestricted = $dayOfMonth !== '*';
        $dowRestricted = $dayOfWeek !== '*';

        if (
            $domRestricted
            && $dowRestricted
        ) {
            return self::matchField($dayOfMonth, (int) $time->format('j'), 1)
                || self::matchDayOfWeek($dayOfWeek, (int) $time->format('w'));
        }

        return self::matchField($dayOfMonth, (int) $time->format('j'), 1)
            && self::matchDayOfWeek($dayOfWeek, (int) $time->format('w'));
    }

    /**
     * @throws InvalidCronExpressionException
     */
    private static function assertPartValid(
        string $part,
        string $fieldName,
        int $minimum,
        int $maximum,
        string $expression,
    ): void {
        if (
            !preg_match(self::PART_PATTERN, $part, $found)
            || (
                isset($found[2])
                && ctype_digit($found[1])
            )
        ) {
            throw InvalidCronExpressionException::unparseableField(field: $part, expression: $expression);
        }

        $bounds = $found[1] === '*' ? [] : explode('-', $found[1]);

        foreach ($bounds as $bound) {
            $number = self::toNumber($bound);

            if (
                $number < $minimum
                || $number > $maximum
            ) {
                throw InvalidCronExpressionException::valueOutOfRange(
                    fieldName: $fieldName,
                    value: $bound,
                    minimum: $minimum,
                    maximum: $maximum,
                    expression: $expression,
                );
            }
        }

        if (
            count($bounds) === 2
            && self::toNumber($bounds[0]) > self::toNumber($bounds[1])
        ) {
            throw InvalidCronExpressionException::descendingRange(range: $found[1], expression: $expression);
        }

        if (
            isset($found[2])
            && self::toNumber($found[2]) < 1
        ) {
            throw InvalidCronExpressionException::invalidStep(part: $part, expression: $expression);
        }
    }

    /**
     * Reads a string of digits without a (int) cast, which turns a very long string into 0 or PHP_INT_MAX.
     */
    private static function toNumber(
        string $digits,
    ): int {
        $significant = ltrim($digits, '0');

        if ($significant === '') {
            return 0;
        }

        return strlen($significant) > 2 ? self::OVERSIZED_NUMBER : (int) $significant;
    }

    /**
     * Sunday is both 0 and 7, so a Sunday matches if the field matches either value.
     */
    private static function matchDayOfWeek(
        string $field,
        int $value,
    ): bool {
        return self::matchField($field, $value)
            || (
                $value === 0
                && self::matchField($field, 7)
            );
    }

    /**
     * Matches a field that validate() has already accepted.
     */
    private static function matchField(
        string $field,
        int $value,
        int $minimum = 0,
    ): bool {
        return array_any(
            explode(',', $field),
            fn (string $part): bool => self::matchPart($part, $value, $minimum),
        );
    }

    private static function matchPart(
        string $part,
        int $value,
        int $minimum,
    ): bool {
        [$range, $step] = array_pad(explode('/', $part, 2), 2, '1');
        $step = self::toNumber($step);

        if ($range === '*') {
            return ($value - $minimum) % $step === 0;
        }

        [$start, $end] = array_map(
            fn (string $digits): int => self::toNumber($digits),
            explode('-', $range, 2) + [1 => $range],
        );

        return $value >= $start
            && $value <= $end
            && ($value - $start) % $step === 0;
    }
}
