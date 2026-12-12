<?php

declare(strict_types=1);

namespace Marko\Validation\Tests\Support\Rules;

use Marko\Validation\Contracts\RuleInterface;

/**
 * A passing rule that counts how often it ran, to show that nothing was validated.
 */
class RecordingRule implements RuleInterface
{
    public private(set) int $calls = 0;

    public function passes(
        string $field,
        mixed $value,
        array $data,
    ): bool {
        $this->calls++;

        return true;
    }

    public function message(
        string $field,
        mixed $value,
    ): string {
        return "The $field field is invalid.";
    }
}
