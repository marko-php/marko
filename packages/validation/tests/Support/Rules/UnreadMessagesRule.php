<?php

declare(strict_types=1);

namespace Marko\Validation\Tests\Support\Rules;

use LogicException;
use Marko\Validation\Contracts\MultiMessageRuleInterface;

/**
 * A failing multi-message rule whose messages must never be read, because a custom message replaces them.
 */
readonly class UnreadMessagesRule implements MultiMessageRuleInterface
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
        throw new LogicException('message() must not be called when a custom message applies.');
    }

    public function messages(
        string $field,
        mixed $value,
    ): array {
        throw new LogicException('messages() must not be called when a custom message applies.');
    }
}
