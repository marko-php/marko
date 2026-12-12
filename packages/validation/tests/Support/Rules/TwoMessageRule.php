<?php

declare(strict_types=1);

namespace Marko\Validation\Tests\Support\Rules;

use Marko\Validation\Contracts\MultiMessageRuleInterface;

readonly class TwoMessageRule implements MultiMessageRuleInterface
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
        return implode(' ', $this->messages($field, $value));
    }

    public function messages(
        string $field,
        mixed $value,
    ): array {
        return ["The $field field is too short.", "The $field field needs a number."];
    }
}
