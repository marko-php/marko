<?php

declare(strict_types=1);

namespace Marko\Encryption\OpenSsl;

use Marko\Encryption\Config\EncryptionConfig;
use Marko\Encryption\Contracts\EncryptionKeyGeneratorInterface;
use Marko\Encryption\Exceptions\EncryptionException;
use Random\RandomException;
use SensitiveParameter;

readonly class OpenSslKeyGenerator implements EncryptionKeyGeneratorInterface
{
    public function __construct(
        private EncryptionConfig $config,
    ) {}

    /**
     * @throws EncryptionException|RandomException
     */
    public function generate(): string
    {
        return base64_encode(random_bytes(new OpenSslCipher($this->config->cipher())->keyLength));
    }

    /**
     * @throws EncryptionException
     */
    public function accepts(
        #[SensitiveParameter] string $key,
    ): bool {
        return new OpenSslCipher($this->config->cipher())->decodeKey($key) !== null;
    }
}
