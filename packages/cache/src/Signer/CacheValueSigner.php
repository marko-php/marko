<?php

declare(strict_types=1);

namespace Marko\Cache\Signer;

use Marko\Cache\Exceptions\TamperedCacheValueException;
use Marko\Encryption\Config\EncryptionConfig;
use Marko\Encryption\Exceptions\EncryptionException;
use Marko\Encryption\HmacSigner;

/**
 * Signs serialized cache payloads with HMAC-SHA256 so a driver never hands
 * unserialize() bytes it did not write itself.
 *
 * The envelope format is: {64-char-hex-hmac}.{serialized-payload}
 *
 * The MAC covers a context string as well as the payload. Drivers pass the
 * storage key the entry lives under, so a validly signed value moved to another
 * key no longer verifies. The HMAC key is a subkey derived from the app
 * encryption key with HKDF, so the key that encrypts data never also signs
 * cache entries.
 *
 * New entries are signed with the current key. Entries are also accepted when
 * signed with a key listed in encryption.previous_keys, so a key rotation does
 * not empty the cache. The key handling lives in HmacSigner; the MAC input is
 * built in macInput().
 */
readonly class CacheValueSigner
{
    /**
     * HKDF info string that scopes the derived subkey to cache entries.
     */
    public const string KEY_PURPOSE = 'marko-cache-signer';

    private const int MAC_LENGTH = 64;

    private const string SEPARATOR = '.';

    private HmacSigner $hmacSigner;

    public function __construct(
        private EncryptionConfig $encryptionConfig,
    ) {
        $this->hmacSigner = new HmacSigner($encryptionConfig, self::KEY_PURPOSE);
    }

    /**
     * Wrap a serialized value in an HMAC-signed envelope bound to $context.
     *
     * @param string $context The storage key the entry is written under
     *
     * @throws TamperedCacheValueException when the signing key is empty or a previous key is malformed
     */
    public function wrap(
        string $serialized,
        string $context,
    ): string {
        return $this->mac($serialized, $context) . self::SEPARATOR . $serialized;
    }

    /**
     * Verify an HMAC-signed envelope and return the inner serialized bytes, or
     * null when the envelope is malformed, unsigned, signed for another context,
     * or its HMAC does not match.
     *
     * A missing signing key or a malformed previous key is a configuration
     * error rather than a bad entry, so it still throws, also for a malformed
     * envelope. Returning null would make a driver delete the entry.
     *
     * @param string $context The storage key the entry was read from
     *
     * @throws TamperedCacheValueException when the signing key is empty or a previous key is malformed
     */
    public function unwrap(
        string $envelope,
        string $context,
    ): ?string {
        $hmac = substr($envelope, 0, self::MAC_LENGTH);
        $separator = substr($envelope, self::MAC_LENGTH, 1);
        $serialized = substr($envelope, self::MAC_LENGTH + 1);

        // The signature is checked before the separator so an empty key is
        // reported even when the envelope is malformed or unsigned.
        $verified = $this->verifies($serialized, $context, $hmac);

        if (
            $separator !== self::SEPARATOR
            || !$verified
        ) {
            return null;
        }

        return $serialized;
    }

    /**
     * Verify an HMAC-signed envelope and return the inner serialized bytes.
     *
     * @param string $context The storage key the entry was read from
     *
     * @throws TamperedCacheValueException when the envelope HMAC does not verify, the key is empty or a previous key is malformed
     */
    public function verifyAndUnwrap(
        string $envelope,
        string $context,
    ): string {
        return $this->unwrap($envelope, $context) ?? throw TamperedCacheValueException::signatureMismatch();
    }

    /**
     * MAC over the length-prefixed context followed by the payload. The length
     * prefix keeps the boundary unambiguous, so no two context/payload pairs
     * produce the same MAC input.
     *
     * @throws TamperedCacheValueException when the signing key is empty or a previous key is malformed
     */
    private function mac(
        string $payload,
        string $context,
    ): string {
        $this->assertKeyIsSet();

        try {
            return $this->hmacSigner->sign($this->macInput($payload, $context));
        } catch (EncryptionException $exception) {
            throw TamperedCacheValueException::invalidSigningKeys($exception);
        }
    }

    /**
     * @throws TamperedCacheValueException when the signing key is empty or a previous key is malformed
     */
    private function verifies(
        string $payload,
        string $context,
        string $hmac,
    ): bool {
        $this->assertKeyIsSet();

        try {
            return $this->hmacSigner->verifies($this->macInput($payload, $context), $hmac);
        } catch (EncryptionException $exception) {
            throw TamperedCacheValueException::invalidSigningKeys($exception);
        }
    }

    private function macInput(
        string $payload,
        string $context,
    ): string {
        return strlen($context) . ':' . $context . $payload;
    }

    /**
     * @throws TamperedCacheValueException when the signing key is empty
     */
    private function assertKeyIsSet(): void
    {
        if ($this->encryptionConfig->key() === '') {
            throw TamperedCacheValueException::emptySigningKey();
        }
    }
}
