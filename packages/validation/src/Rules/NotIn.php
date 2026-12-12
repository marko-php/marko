<?php

declare(strict_types=1);

namespace Marko\Validation\Rules;

use Marko\Validation\Contracts\ParameterizedRuleInterface;

class NotIn implements ParameterizedRuleInterface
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
                fn (mixed $disallowed) => is_numeric($disallowed)
                    && (float) $disallowed === (float) $value,
            );
        }

        return !in_array($value, $this->values, true);
    }

    public function message(
        string $field,
        mixed $value,
    ): string {
        return "The $field field must not be one of: {$this->disallowed()}.";
    }

    public function parameters(): array
    {
        return [
            'values' => $this->disallowed(),
        ];
    }

    private function disallowed(): string
    {
        return implode(', ', array_map(
            static fn (mixed $v): string => is_string($v) ? "'$v'" : (string) $v,
            $this->values,
        ));
    }
}
