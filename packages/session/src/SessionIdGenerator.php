<?php

declare(strict_types=1);

namespace Marko\Session;

use Random\RandomException;

/**
 * Creates session ids: 128 bits from a CSPRNG as 32 lowercase hex characters,
 * the same format and entropy as PHP's own default id.
 */
readonly class SessionIdGenerator
{
    /**
     * @throws RandomException
     */
    public function generate(): string
    {
        return bin2hex(random_bytes(16));
    }
}
