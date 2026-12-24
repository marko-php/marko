<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Encryption\Contracts\EncryptorInterface;
use Marko\Encryption\Exceptions\DecryptionException;
use Marko\Encryption\OpenSsl\OpenSslEncryptor;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    env: ['ENCRYPTION_KEY' => base64_encode(str_repeat('k', 32))],
    use: function (Application $app): void {
        $encryptor = $app->container->get(EncryptorInterface::class);
        $encrypted = $encryptor->encrypt('card 4242');
        $payload = json_decode((string) base64_decode($encrypted, true), true);

        expect($encryptor)->toBeInstanceOf(OpenSslEncryptor::class)
            ->and($encrypted)->not->toContain('card 4242')
            ->and($payload)->toHaveKeys(['iv', 'value', 'tag'])
            ->and($encryptor->decrypt($encrypted))->toBe('card 4242')
            ->and($encryptor->encrypt('card 4242'))->not->toBe($encrypted);

        // Flip one bit of the first byte, so the value always differs from the original.
        $value = (string) base64_decode($payload['value'], true);
        $payload['value'] = base64_encode(chr(ord($value[0]) ^ 1) . substr($value, 1));
        $tampered = base64_encode(json_encode($payload, JSON_THROW_ON_ERROR));

        expect(fn () => $encryptor->decrypt($tampered))->toThrow(DecryptionException::class);

        $generated = runIntegrationCommand($app, 'encryption:key');
        $key = rtrim($generated['output'], "\n");

        expect($generated['exitCode'])->toBe(0)
            ->and($generated['output'])->toBe($key . "\n")
            ->and(strlen((string) base64_decode($key, true)))->toBe(32);
    },
);
