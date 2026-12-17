<?php

declare(strict_types=1);

use Marko\Encryption\Config\EncryptionConfig;
use Marko\Encryption\Contracts\EncryptionKeyGeneratorInterface;
use Marko\Encryption\Exceptions\EncryptionException;
use Marko\Encryption\OpenSsl\OpenSslEncryptor;
use Marko\Encryption\OpenSsl\OpenSslKeyGenerator;
use Marko\Testing\Fake\FakeConfigRepository;

function createKeylessEncryptionConfig(
    string $cipher = 'aes-256-gcm',
): EncryptionConfig {
    return new EncryptionConfig(new FakeConfigRepository([
        'encryption.cipher' => $cipher,
    ]));
}

describe('OpenSslKeyGenerator', function (): void {
    it('generates a key the encryptor accepts', function (): void {
        $key = new OpenSslKeyGenerator(createKeylessEncryptionConfig())->generate();

        $encryptor = new OpenSslEncryptor(new EncryptionConfig(new FakeConfigRepository([
            'encryption.key' => $key,
            'encryption.cipher' => 'aes-256-gcm',
            'encryption.previous_keys' => [],
            'encryption.aad_fallback' => true,
        ])));

        expect($encryptor->decrypt($encryptor->encrypt('secret')))->toBe('secret');
    });

    it('generates a key of the length the configured cipher needs', function (string $cipher, int $length): void {
        $key = new OpenSslKeyGenerator(createKeylessEncryptionConfig($cipher))->generate();

        expect(strlen(base64_decode($key, true)))->toBe($length);
    })->with([
        ['aes-128-gcm', 16],
        ['aes-192-gcm', 24],
        ['aes-256-gcm', 32],
        ['AES-256-GCM', 32],
    ]);

    it('accepts only base64 keys of the cipher\'s length', function (): void {
        $generator = new OpenSslKeyGenerator(createKeylessEncryptionConfig());

        expect($generator->accepts(base64_encode(random_bytes(32))))->toBeTrue()
            ->and($generator->accepts(base64_encode(random_bytes(16))))->toBeFalse()
            ->and($generator->accepts('not base64!'))->toBeFalse()
            ->and($generator->accepts(''))->toBeFalse();
    });

    it('throws for a cipher the encryptor would refuse', function (string $cipher): void {
        $generator = new OpenSslKeyGenerator(createKeylessEncryptionConfig($cipher));

        expect(fn () => $generator->generate())->toThrow(EncryptionException::class)
            ->and(fn () => $generator->accepts('AAAA'))->toThrow(EncryptionException::class);
    })->with([
        'unknown' => 'no-such-cipher',
        'not AEAD' => 'aes-256-cbc',
    ]);

    it('binds the key generator in module.php', function (): void {
        $module = require dirname(__DIR__, 2) . '/module.php';

        expect($module['bindings'])->toHaveKey(EncryptionKeyGeneratorInterface::class)
            ->and($module['bindings'][EncryptionKeyGeneratorInterface::class])->toBe(OpenSslKeyGenerator::class);
    });

    it('generates a different key each time', function (): void {
        $generator = new OpenSslKeyGenerator(createKeylessEncryptionConfig());

        expect($generator->generate())->not->toBe($generator->generate());
    });
});
