---
title: marko/encryption
description: Interfaces for encryption — defines how data is encrypted and decrypted, not which cipher is used.
---

Interfaces for encryption --- defines how data is encrypted and decrypted, not which cipher is used. Encryption provides the `EncryptorInterface` contract and shared infrastructure for Marko's encryption system. Type-hint against the interface in your modules and let the installed driver handle the cryptographic implementation. Includes configuration for key management and rich exceptions for invalid keys and corrupted payloads.

**This package defines contracts only.** Install a driver for implementation:

- [`marko/encryption-openssl`](/docs/packages/encryption-openssl/) --- OpenSSL with AES-256-GCM (recommended)

## Installation

```bash
composer require marko/encryption
```

Note: You typically install a driver package (like `marko/encryption-openssl`) which requires this automatically.

## Usage

### Type-Hinting the Encryptor

Inject `EncryptorInterface` wherever you need encryption:

```php title="app/web/src/Service/TokenService.php"
<?php

declare(strict_types=1);

namespace App\Web\Service;

use JsonException;
use Marko\Encryption\Contracts\EncryptorInterface;

readonly class TokenService
{
    public function __construct(
        private EncryptorInterface $encryptor,
    ) {}

    /**
     * @throws JsonException
     */
    public function issueToken(
        array $payload,
    ): string {
        $json = json_encode($payload, JSON_THROW_ON_ERROR);

        return $this->encryptor->encrypt($json);
    }

    /**
     * @throws JsonException
     */
    public function verifyToken(
        string $token,
    ): array {
        $json = $this->encryptor->decrypt($token);

        return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }
}
```

### Binding Ciphertext with Associated Data

`encrypt()` and `decrypt()` take an optional `$aad` (associated data) argument. The associated data is authenticated but neither encrypted nor stored in the payload, so decryption only succeeds when the same `$aad` is passed back. Use it to bind a ciphertext to where it lives, so it cannot be copied into another field and still decrypt:

```php
$encrypted = $this->encryptor->encrypt($ssn, 'users.ssn');

$this->encryptor->decrypt($encrypted, 'users.ssn');      // the SSN
$this->encryptor->decrypt($encrypted, 'users.nickname'); // throws DecryptionException
```

Values encrypted before you started passing `$aad` were bound to empty associated data. While `encryption.aad_fallback` is `true` (the default for this release), a failed decryption with a non-empty `$aad` is retried with empty associated data, so those values keep decrypting. Re-encrypt them (read and save each value) and then set `ENCRYPTION_AAD_FALLBACK=false`; until you do, legacy values can still be moved between fields. The default changes to `false` in a future release.

### Generating a Key

`encryption:key` generates a key of the length the configured cipher needs:

```bash
marko encryption:key          # print a new key
marko encryption:key --write  # set it as ENCRYPTION_KEY in .env
```

`--write` refuses when `ENCRYPTION_KEY` already has a value, and the command never prints an existing key. It also works without an encryption driver, in an app that needs the key only for the cache or the queue. See [Writing a secret to .env](/docs/packages/config/#writing-a-secret-to-env) for when it refuses.

### Rotating the Key

```bash
marko encryption:key --write --force
```

This sets a new `ENCRYPTION_KEY` and puts the old one first in `ENCRYPTION_PREVIOUS_KEYS`. Where the keys are set in the server's environment instead of `.env`, print a new key with `marko encryption:key` and make the same two changes there:

```dotenv
ENCRYPTION_KEY=new-base64-key
ENCRYPTION_PREVIOUS_KEYS=old-base64-key,older-base64-key
```

New values always use the current key. While the old key is listed, these stay valid:

- encrypted values
- waiting jobs and failed jobs
- cached values

After a change, restart running workers and every long-running server. Run `marko discovery:cache` again if the server uses the discovery cache.

#### One Server

1. Stop the workers.
2. Run `marko encryption:key --write --force`.
3. Start the workers.

A worker that still has the old key refuses jobs signed with the new one. A refused job is lost in practice:

- The database and Redis queues store it as a failed job that `queue:retry` cannot run.
- RabbitMQ drops the message, unless the queue has a dead-letter exchange.

#### Several Servers

Print one new key with `marko encryption:key`. Do not run `--write --force` on each server: each would get another key.

1. Add the new key to `ENCRYPTION_PREVIOUS_KEYS` on every server. Restart every server before step 2.
2. Make it `ENCRYPTION_KEY` on every server, and put the old key in `ENCRYPTION_PREVIOUS_KEYS`. Restart.

#### Removing the Old Key

Remove the old key only when all of these are true:

- Stored values are re-encrypted.
- Every job queued before the rotation is done: delayed jobs, retries and failed jobs you still want to retry. An empty queue is not enough. A released or retried job keeps old parts: the event of an async observer keeps its first signature, and a webhook job keeps its secret encrypted with the old key.
- Cached values have expired. A value without expiry never does, so run `marko cache:clear`.

Then run `marko discovery:cache` (if used) and restart the workers and every long-running server. With the Redis cache driver, also run `marko cache:clear`, because reading a value signed with a removed key throws. The file driver treats it as a miss.

#### A Leaked Key

While a key is listed, whoever has it and can write to the queue or cache storage can run code in the app. Do not wait for old jobs to finish. In this order:

1. Stop the workers and take the site offline.
2. Rotate the key.
3. Re-encrypt the stored values. The old key must still be listed for this.
4. Remove the old key. Run `marko discovery:cache` if used, and `marko cache:clear`.
5. Start the site and the workers.

Jobs signed with the old key are now refused. Dispatch them again from your own data. Do not list the key again to rescue them, because a forged job looks the same.

If nothing is stored encrypted, skip step 3. Without a safe copy of the old key, values that were not re-encrypted are lost.

#### Valid Entries

A previous key must be base64 of at least 16 bytes, also without an encryption driver. A malformed entry makes every cache and queue operation that signs or verifies throw. With a driver, each previous key must also fit the configured cipher, or construction fails. An app that signs with a key that is not base64 cannot list it: let the queue run empty before you change it.

### Encrypting Entity Columns

To store an entity property encrypted, mark it `#[Encrypted]` instead of encrypting and decrypting by hand in a repository. `marko/database` encrypts on save and decrypts on hydration using the bound `EncryptorInterface`, binding each value to its `table.column` as associated data. See [Encrypted Columns](/docs/packages/database/#encrypted-columns). JSON holds the decrypted value, so add [`#[Hidden]`](/docs/packages/database/#hidden-properties) as well to keep it out of JSON.

### Configuration

The `EncryptionConfig` class provides typed access to encryption configuration values as public properties:

```php title="app/web/src/Service/MyService.php"
<?php

declare(strict_types=1);

namespace App\Web\Service;

use Marko\Encryption\Config\EncryptionConfig;

class MyService
{
    public function __construct(
        private EncryptionConfig $encryptionConfig,
    ) {}

    public function setup(): void
    {
        $key = $this->encryptionConfig->key;
        $cipher = $this->encryptionConfig->cipher;
        $previousKeys = $this->encryptionConfig->previousKeys;
        $aadFallback = $this->encryptionConfig->aadFallback;
    }
}
```

Set the encryption key and cipher in your config:

```php title="config/encryption.php"
<?php

declare(strict_types=1);

use Marko\Config\Env;

return [
    'key' => Env::string('ENCRYPTION_KEY', ''),
    'cipher' => Env::string('ENCRYPTION_CIPHER', 'aes-256-gcm'),
    'previous_keys' => Env::list('ENCRYPTION_PREVIOUS_KEYS', []),
    'aad_fallback' => Env::bool('ENCRYPTION_AAD_FALLBACK', true),
];
```

| Key | Env variable | Default | Description |
|-----|--------------|---------|-------------|
| `key` | `ENCRYPTION_KEY` | `''` | Base64-encoded key. Its length must match the cipher: 32 bytes for `aes-256-*`, 24 for `aes-192-*`, 16 for `aes-128-*` |
| `cipher` | `ENCRYPTION_CIPHER` | `aes-256-gcm` | AEAD cipher (`-gcm` or `-ccm`) |
| `previous_keys` | `ENCRYPTION_PREVIOUS_KEYS` | `[]` | Comma-separated retired keys, used for decryption and for verifying signatures (see [Rotating the Key](#rotating-the-key)) |
| `aad_fallback` | `ENCRYPTION_AAD_FALLBACK` | `true` | Retry decryption with empty associated data (see [Binding Ciphertext with Associated Data](#binding-ciphertext-with-associated-data)) |

Generate a key with `marko encryption:key` (see [Generating a Key](#generating-a-key)).

## API Reference

### EncryptorInterface

```php
use Marko\Encryption\Contracts\EncryptorInterface;

public function encrypt(
    #[SensitiveParameter] string $value,
    string $aad = '',
): string;
public function decrypt(
    string $encrypted,
    string $aad = '',
): string;
```

The plaintext `$value` carries `#[SensitiveParameter]`, so it is hidden from stack traces. Attributes are not inherited, so a custom encryptor must repeat it on its own `encrypt()`.

`encrypt()` throws `EncryptionException` on failure. `decrypt()` throws `DecryptionException` for invalid payloads, wrong keys, mismatched associated data, or tampered data.

### EncryptionKeyGeneratorInterface

```php
use Marko\Encryption\Contracts\EncryptionKeyGeneratorInterface;

public function generate(): string;
public function accepts(#[SensitiveParameter] string $key): bool;
```

`generate()` returns a new key in the form `encryption.key` takes, and `accepts()` says whether the configured cipher can use a key. An encryption driver binds its own implementation. Without a driver, `marko/encryption` falls back to `FallbackKeyGenerator`, which knows the key length of the AES ciphers and throws `NoDriverException` for any other.

### EncryptionConfig

A [typed config object](/docs/packages/config/#typed-config-objects) for the `encryption.*` keys, marked `#[ConfigSection('encryption')]`. It is a `readonly` class with public properties:

| Property | Description |
|---|---|
| `string $key` | `encryption.key`, an empty string when none is set |
| `string $cipher` | `encryption.cipher` |
| `array $previousKeys` | `encryption.previous_keys`, a list of strings |
| `bool $aadFallback` | `encryption.aad_fallback` |

A missing `cipher` or `aad_fallback`, or a value of the wrong type, stops the boot. The `key` may be null or empty: the app still boots, and signing or encrypting throws `EncryptionException`. A `previous_keys` entry that is not a string stops the boot with a `ConfigException` naming `encryption.previous_keys.<index>`, never the key text.

### HmacSigner

`marko/cache` and `marko/queue` sign with `HmacSigner`. It signs with a subkey of the current key, and verifies with the current key and the previous keys.

```php
use Marko\Encryption\Config\EncryptionConfig;
use Marko\Encryption\HmacSigner;

$signer = new HmacSigner($encryptionConfig, 'my-purpose'); // one purpose, one subkey

$signature = $signer->sign($message);        // 64 hex characters
$signer->verifies($message, $signature);     // bool
```

Both methods check the key settings first and throw `EncryptionException` when the current key is empty or a previous key is malformed. See [Rotating the Key](#rotating-the-key).

### Exceptions

| Exception | Description |
|-----------|-------------|
| `EncryptionException` | Base exception for all encryption errors --- includes `getContext()` and `getSuggestion()` methods |
| `DecryptionException` | Thrown when decryption fails (invalid payload, wrong key, or tampered data) |

`DecryptionException` extends `EncryptionException` and provides static factory methods:

```php
use Marko\Encryption\Exceptions\DecryptionException;

DecryptionException::invalidPayload(); // corrupted or tampered data
DecryptionException::invalidKey();     // wrong encryption key
DecryptionException::invalidTagLength(actual: 1, expected: 16); // truncated authentication tag
DecryptionException::invalidIvLength(actual: 8, expected: 12);  // IV length does not match the cipher
```

`EncryptionException` factories raised when the encryptor is constructed:

```php
use Marko\Encryption\Exceptions\EncryptionException;

EncryptionException::invalidKeyLength(cipher: 'aes-128-gcm', expectedLength: 16);             // key missing, not base64, or wrong length
EncryptionException::invalidPreviousKey(index: 0, cipher: 'aes-256-gcm', expectedLength: 32); // a previous_keys entry is invalid
EncryptionException::invalidCipher('not-a-cipher');                                            // unknown to OpenSSL
EncryptionException::nonAeadCipher('aes-256-cbc');                                             // not an AEAD mode
```

`EncryptionException` factories raised by `HmacSigner`:

```php
use Marko\Encryption\Exceptions\EncryptionException;

EncryptionException::emptySigningKey();                   // encryption.key is empty
EncryptionException::malformedPreviousSigningKey(0); // not base64 of at least 16 bytes; names the position, never the key
```
