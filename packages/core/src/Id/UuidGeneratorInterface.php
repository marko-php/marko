<?php

declare(strict_types=1);

namespace Marko\Core\Id;

use Random\RandomException;

/**
 * Generates universally unique identifiers. Code that needs an id (job ids,
 * notification ids, webhook ids) asks for it through this contract, so tests
 * can supply known values (FakeUuidGenerator in marko/testing).
 */
interface UuidGeneratorInterface
{
    /**
     * Generate an RFC 9562 UUID in lowercase 8-4-4-4-12 hex form.
     *
     * @throws RandomException When no source of randomness is available
     */
    public function generate(): string;
}
