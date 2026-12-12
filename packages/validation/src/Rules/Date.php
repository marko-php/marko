<?php

declare(strict_types=1);

namespace Marko\Validation\Rules;

use DateTimeInterface;
use Marko\Validation\Contracts\ParameterizedRuleInterface;
use Marko\Validation\Validation\DateValue;

readonly class Date implements ParameterizedRuleInterface
{
    public function __construct(
        private ?string $format = null,
    ) {}

    public function passes(
        string $field,
        mixed $value,
        array $data,
    ): bool {
        if (
            $value === null
            || $value === ''
        ) {
            return true;
        }

        if ($this->format === null) {
            return DateValue::timestamp($value) !== null;
        }

        if ($value instanceof DateTimeInterface) {
            return true;
        }

        if (!is_string($value)) {
            return false;
        }

        $date = date_create_from_format($this->format, $value);

        return $date !== false
            && $date->format($this->format) === $value;
    }

    public function message(
        string $field,
        mixed $value,
    ): string {
        if ($this->format !== null) {
            return "The $field field must be a valid date in the format $this->format.";
        }

        return "The $field field must be a valid date.";
    }

    public function parameters(): array
    {
        if ($this->format === null) {
            return [];
        }

        return [
            'format' => $this->format,
        ];
    }
}
