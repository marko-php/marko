<?php

declare(strict_types=1);

namespace Marko\Validation\Tests\Support\Rules;

use Marko\Validation\Contracts\ParameterizedRuleInterface;

/**
 * A failing rule that exposes a parameter named field, which is reserved for the field name.
 */
readonly class FieldParameterRule implements ParameterizedRuleInterface
{
    public function passes(
        string $field,
        mixed $value,
        array $data,
    ): bool {
        return false;
    }

    public function message(
        string $field,
        mixed $value,
    ): string {
        return "The $field field is wrong.";
    }

    public function parameters(): array
    {
        return [
            'field' => 'other',
        ];
    }
}
