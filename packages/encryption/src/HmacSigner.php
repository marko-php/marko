<?php

declare(strict_types=1);

namespace Marko\Encryption;

use Marko\Encryption\Config\EncryptionConfig;
use Marko\Encryption\Exceptions\EncryptionException;
use SensitiveParameter;

/**
 * Signs with a subkey of the current encryption key, and verifies with the current and the previous keys.
 */
readonly class HmacSigner
{
    /**
     * The shortest key `encryption:key` produces (the 128-bit ciphers).
     */
    private const int MIN_PREVIOUS_KEY_BYTES = 16;

    /**
     * @param string $purpose HKDF info string: one purpose, one subkey
     */
    public function __construct(
        private EncryptionConfig $encryptionConfig,
        private string $purpose,
    ) {}

    /**
     * @return string 64 hex characters
     *
     * @throws EncryptionException
     */
    public function sign(
        string $message,
    ): string {
        return $this->signWith($message, array_first($this->keys()));
    }

    /**
     * @throws EncryptionException
     */
    public function verifies(
        string $message,
        string $signature,
    ): bool {
        $matched = false;

        foreach ($this->keys() as $key) {
            $matched = hash_equals($this->signWith($message, $key), $signature)
                || $matched;
        }

        return $matched;
    }

    /**
     * The current key, then the previous keys. The whole configuration is checked before anything is compared.
     *
     * @return non-empty-list<string>
     *
     * @throws EncryptionException
     */
    private function keys(): array
    {
        $current = $this->encryptionConfig->key();

        if ($current === '') {
            throw EncryptionException::emptySigningKey();
        }

        $keys = [$current];

        foreach ($this->encryptionConfig->previousKeys() as $index => $key) {
            $decoded = base64_decode($key, true);

            if (
                $decoded === false
                || strlen($decoded) < self::MIN_PREVIOUS_KEY_BYTES
            ) {
                throw EncryptionException::malformedPreviousSigningKey($index);
            }

            $keys[] = $key;
        }

        return $keys;
    }

    /**
     * The HKDF input is the key exactly as configured (the base64 text, not the decoded bytes).
     */
    private function signWith(
        string $message,
        #[SensitiveParameter] string $key,
    ): string {
        return hash_hmac('sha256', $message, hash_hkdf('sha256', $key, 32, $this->purpose));
    }
}
