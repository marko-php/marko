<?php

declare(strict_types=1);

namespace Marko\Tests\Fixtures\SensitiveParameter;

use SensitiveParameter;

/**
 * Follows the rule: every credential parameter carries the attribute.
 */
readonly class MarkedCredentialParameters implements MarkedVerifierInterface
{
    public function __construct(
        #[SensitiveParameter]
        public string $healthSecret,
    ) {}

    public function login(
        string $username,
        #[SensitiveParameter]
        string $password,
    ): bool {
        return $username !== ''
            && $password !== '';
    }

    public function verify(
        #[SensitiveParameter]
        string $candidate,
    ): bool {
        return $candidate !== '';
    }
}
