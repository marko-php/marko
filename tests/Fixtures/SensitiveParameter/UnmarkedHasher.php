<?php

declare(strict_types=1);

namespace Marko\Tests\Fixtures\SensitiveParameter;

/**
 * Deliberately violates the rule: the plaintext parameter has a generic name,
 * so only the explicit list can require the attribute.
 */
class UnmarkedHasher
{
    public function hash(
        string $value,
    ): string {
        return strrev($value);
    }
}
