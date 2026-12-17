<?php

declare(strict_types=1);

namespace Marko\Encryption\OpenSsl;

use Marko\Encryption\Exceptions\EncryptionException;
use SensitiveParameter;

readonly class OpenSslCipher
{
    public string $name;

    public int $ivLength;

    public int $keyLength;

    /**
     * @throws EncryptionException
     */
    public function __construct(
        string $cipher,
    ) {
        $cipher = strtolower($cipher);

        if (!in_array($cipher, openssl_get_cipher_methods(), true)) {
            throw EncryptionException::invalidCipher($cipher);
        }

        if (
            !str_ends_with($cipher, '-gcm')
            && !str_ends_with($cipher, '-ccm')
        ) {
            throw EncryptionException::nonAeadCipher($cipher);
        }

        $ivLength = openssl_cipher_iv_length($cipher);
        $keyLength = openssl_cipher_key_length($cipher);

        if (
            $ivLength === false
            || $keyLength === false
        ) {
            throw new EncryptionException(
                message: "Failed to determine IV or key length for cipher '$cipher'",
                context: 'Initializing OpenSSL encryptor at construction',
                suggestion: 'Ensure the cipher is supported by the installed OpenSSL version',
            );
        }

        $this->name = $cipher;
        $this->ivLength = $ivLength;
        $this->keyLength = $keyLength;
    }

    /**
     * Decode a base64 key, or null when it is not valid base64 or not exactly the cipher's key length.
     */
    public function decodeKey(
        #[SensitiveParameter] string $encoded,
    ): ?string {
        $key = base64_decode($encoded, true);

        return ($key !== false && strlen($key) === $this->keyLength)
            ? $key
            : null;
    }
}
