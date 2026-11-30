<?php

declare(strict_types=1);

namespace Marko\Tests\Fixtures\SensitiveParameter;

/**
 * Deliberately violates the rule: the plaintext parameter has a generic name,
 * so only the explicit list can require the attribute.
 */
class UnmarkedEncryptor
{
    public function encrypt(
        string $value,
        string $aad = '',
    ): string {
        return strrev($value) . $aad;
    }
}
