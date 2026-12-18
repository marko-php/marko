<?php

declare(strict_types=1);

namespace Marko\Queue\Database\Tests\Fixtures;

use Marko\Encryption\Config\EncryptionConfig;

class EncryptionConfigs
{
    /**
     * An EncryptionConfig with the values of the shipped config file, apart from the ones given.
     *
     * @param array<string> $previousKeys
     */
    public static function create(
        string $key,
        array $previousKeys = [],
        string $cipher = 'aes-256-gcm',
        bool $aadFallback = true,
    ): EncryptionConfig {
        return new EncryptionConfig(
            key: $key,
            cipher: $cipher,
            previousKeys: $previousKeys,
            aadFallback: $aadFallback,
        );
    }
}
