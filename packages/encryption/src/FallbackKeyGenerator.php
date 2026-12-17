<?php

declare(strict_types=1);

namespace Marko\Encryption;

use Marko\Encryption\Config\EncryptionConfig;
use Marko\Encryption\Contracts\EncryptionKeyGeneratorInterface;
use Marko\Encryption\Exceptions\NoDriverException;
use Random\RandomException;
use SensitiveParameter;

/**
 * Backup key generator for apps that sign with ENCRYPTION_KEY but install no encryption driver.
 * It knows the key length of the AES ciphers only; a driver binding replaces it.
 */
readonly class FallbackKeyGenerator implements EncryptionKeyGeneratorInterface
{
    public function __construct(
        private EncryptionConfig $encryptionConfig,
    ) {}

    /**
     * @throws NoDriverException|RandomException
     */
    public function generate(): string
    {
        return base64_encode(random_bytes($this->keyLength()));
    }

    /**
     * @throws NoDriverException
     */
    public function accepts(
        #[SensitiveParameter] string $key,
    ): bool {
        $decoded = base64_decode($key, true);

        return $decoded !== false
            && strlen($decoded) === $this->keyLength();
    }

    /**
     * @throws NoDriverException
     */
    private function keyLength(): int
    {
        $cipher = strtolower($this->encryptionConfig->cipher());

        return match (true) {
            str_starts_with($cipher, 'aes-128-') => 16,
            str_starts_with($cipher, 'aes-192-') => 24,
            str_starts_with($cipher, 'aes-256-') => 32,
            default => throw NoDriverException::noDriverInstalled(),
        };
    }
}
