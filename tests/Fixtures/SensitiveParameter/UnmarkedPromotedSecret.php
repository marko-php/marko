<?php

declare(strict_types=1);

namespace Marko\Tests\Fixtures\SensitiveParameter;

/**
 * Deliberately violates the rule: a constructor-promoted credential property
 * without the attribute.
 */
readonly class UnmarkedPromotedSecret
{
    public function __construct(
        public string $healthSecret,
    ) {}
}
