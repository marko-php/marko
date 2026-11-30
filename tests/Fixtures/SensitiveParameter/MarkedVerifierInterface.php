<?php

declare(strict_types=1);

namespace Marko\Tests\Fixtures\SensitiveParameter;

use SensitiveParameter;

interface MarkedVerifierInterface
{
    public function verify(
        #[SensitiveParameter]
        string $plain,
    ): bool;
}
