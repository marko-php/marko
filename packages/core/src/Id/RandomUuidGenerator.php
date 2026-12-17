<?php

declare(strict_types=1);

namespace Marko\Core\Id;

use Random\RandomException;

/**
 * Generates version 4 (random) UUIDs from random_bytes().
 */
class RandomUuidGenerator implements UuidGeneratorInterface
{
    /**
     * @throws RandomException When no source of randomness is available
     */
    public function generate(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
