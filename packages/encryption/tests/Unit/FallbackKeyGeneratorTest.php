<?php

declare(strict_types=1);

use Marko\Encryption\Config\EncryptionConfig;
use Marko\Encryption\Exceptions\NoDriverException;
use Marko\Encryption\FallbackKeyGenerator;
use Marko\Testing\Fake\FakeConfigRepository;

function createFallbackKeyGenerator(
    string $cipher = 'aes-256-gcm',
): FallbackKeyGenerator {
    return new FallbackKeyGenerator(new EncryptionConfig(new FakeConfigRepository([
        'encryption.cipher' => $cipher,
    ])));
}

describe('FallbackKeyGenerator', function (): void {
    it('generates a key of the length the configured cipher needs', function (string $cipher, int $length): void {
        $generator = createFallbackKeyGenerator($cipher);
        $key = $generator->generate();

        expect(strlen(base64_decode($key, true)))->toBe($length)
            ->and($generator->generate())->not->toBe($key);
    })->with([
        ['aes-128-gcm', 16],
        ['aes-192-ccm', 24],
        ['aes-256-gcm', 32],
        ['AES-256-GCM', 32],
    ]);

    it('accepts only base64 keys of the cipher\'s length', function (): void {
        $generator = createFallbackKeyGenerator();

        expect($generator->accepts(base64_encode(random_bytes(32))))->toBeTrue()
            ->and($generator->accepts(base64_encode(random_bytes(16))))->toBeFalse()
            ->and($generator->accepts('not base64!'))->toBeFalse()
            ->and($generator->accepts(''))->toBeFalse();
    });

    it('throws NoDriverException for a cipher whose key length it cannot know', function (): void {
        $generator = createFallbackKeyGenerator('chacha20-poly1305');

        expect(fn () => $generator->generate())->toThrow(NoDriverException::class)
            ->and(fn () => $generator->accepts(base64_encode(random_bytes(32))))->toThrow(NoDriverException::class);
    });
});
