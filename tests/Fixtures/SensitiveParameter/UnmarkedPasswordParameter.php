<?php

declare(strict_types=1);

namespace Marko\Tests\Fixtures\SensitiveParameter;

/**
 * Deliberately violates the rule: a credential parameter without the attribute.
 */
class UnmarkedPasswordParameter
{
    public function login(
        string $username,
        string $password,
    ): bool {
        return $username !== ''
            && $password !== '';
    }
}
