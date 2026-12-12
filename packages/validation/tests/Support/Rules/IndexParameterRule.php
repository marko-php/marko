<?php

declare(strict_types=1);

namespace Marko\Validation\Tests\Support\Rules;

use Marko\Validation\Contracts\ParameterizedRuleInterface;

/**
 * The bound form of IndexBindingRule: it exposes the first index it was bound to, which is `*` until data is checked.
 */
readonly class IndexParameterRule implements ParameterizedRuleInterface
{
    public function __construct(
        private string $first,
    ) {}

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
            'first' => $this->first,
        ];
    }
}
