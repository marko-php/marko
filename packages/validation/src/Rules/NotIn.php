<?php

declare(strict_types=1);

namespace Marko\Validation\Rules;

use Marko\Validation\Contracts\RuleInterface;

class NotIn implements RuleInterface
{
    /**
     * @var array<mixed>
     */
    private readonly array $values;

    public function __construct(
        mixed ...$values,
    ) {
        $this->values = $values;
    }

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

        if (is_numeric($value)) {
            return !array_any(
                $this->values,
                fn (mixed $disallowed): bool => is_numeric($disallowed)
                    && (float) $disallowed === (float) $value,
            );
        }

        return !in_array($value, $this->values, true);
    }

    public function message(
        string $field,
        mixed $value,
    ): string {
        $disallowed = implode(', ', array_map(
            static fn ($v): string => is_string($v) ? "'$v'" : (string) $v,
            $this->values,
        ));

        return "The $field field must not be one of: $disallowed.";
    }
}
