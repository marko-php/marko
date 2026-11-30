<?php

declare(strict_types=1);

namespace Marko\Tests\Fixtures\SensitiveParameter;

/**
 * Deliberately violates the rule: attributes are not inherited, so renaming
 * the parameter and dropping the attribute leaks the value into traces.
 */
class DroppedAttributeVerifier implements MarkedVerifierInterface
{
    public function verify(
        string $candidate,
    ): bool {
        return $candidate !== '';
    }
}
