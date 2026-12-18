<?php

declare(strict_types=1);

namespace Marko\Encryption\Config;

use Marko\Config\Attributes\ConfigSection;
use Marko\Config\Attributes\ListOf;
use SensitiveParameter;

#[ConfigSection('encryption')]
readonly class EncryptionConfig
{
    /** @var string The base64 key; empty when none is set, which is refused where it is used */
    public string $key;

    /**
     * @param string|null $key The base64 key; null or empty means none is set. An app without a key still boots
     * @param string $cipher The cipher the driver encrypts with
     * @param array<string> $previousKeys Retired base64 keys (newest first), tried for decryption and for verifying signatures
     * @param bool $aadFallback Whether decryption with associated data falls back to empty associated data
     */
    public function __construct(
        #[SensitiveParameter] ?string $key,
        public string $cipher,
        #[SensitiveParameter] #[ListOf('string')] public array $previousKeys,
        public bool $aadFallback,
    ) {
        $this->key = $key ?? '';
    }
}
