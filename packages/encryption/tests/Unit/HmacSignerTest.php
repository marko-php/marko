<?php

declare(strict_types=1);

use Marko\Encryption\Config\EncryptionConfig;
use Marko\Encryption\Exceptions\EncryptionException;
use Marko\Encryption\HmacSigner;
use Marko\Testing\Fake\FakeConfigRepository;

const HMAC_TEST_PURPOSE = 'marko-test-purpose';

function hmacTestKey(
    string $byte,
    int $length = 32,
): string {
    return base64_encode(str_repeat($byte, $length));
}

/**
 * @param array<int|string, mixed> $previousKeys
 */
function hmacSigner(
    string $key,
    array $previousKeys = [],
    string $purpose = HMAC_TEST_PURPOSE,
): HmacSigner {
    return new HmacSigner(
        new EncryptionConfig(new FakeConfigRepository([
            'encryption.key' => $key,
            'encryption.previous_keys' => $previousKeys,
        ])),
        $purpose,
    );
}

/**
 * The signature as it is built from the key text, never from the decoded bytes.
 */
function hmacExpected(
    string $key,
    string $message,
    string $purpose = HMAC_TEST_PURPOSE,
): string {
    return hash_hmac('sha256', $message, hash_hkdf('sha256', $key, 32, $purpose));
}

/**
 * The signature a holder of exactly this key text could make. An empty key cannot go through
 * hash_hkdf(), so the subkey an attacker would use for it is built by hand.
 */
function hmacSignatureOfKeyText(
    string $key,
    string $message,
): string {
    if ($key !== '') {
        return hmacExpected($key, $message);
    }

    return hash_hmac(
        'sha256',
        $message,
        hash_hmac('sha256', HMAC_TEST_PURPOSE . "\x01", hash_hmac('sha256', '', str_repeat("\0", 32), true), true),
    );
}

function hmacThrown(
    Closure $operation,
): ?EncryptionException {
    try {
        $operation();
    } catch (EncryptionException $exception) {
        return $exception;
    }

    return null;
}

describe('HmacSigner', function (): void {
    it('signs with a subkey of the current key', function (): void {
        $current = hmacTestKey('a');
        $previous = hmacTestKey('b');

        $signature = hmacSigner($current, [$previous])->sign('message');

        expect($signature)->toBe(hmacExpected($current, 'message'))
            ->and($signature)->toHaveLength(64)
            ->and(hmacSigner($current, [$previous], 'marko-other-purpose')->sign('message'))
            ->not->toBe($signature)
            ->and(hmacSigner($current)->sign('message'))
            ->toBe($signature);
    });

    it('refuses a signature no configured key made', function (
        string $message,
        string $signature,
    ): void {
        $signer = hmacSigner(hmacTestKey('a'), [hmacTestKey('b'), hmacTestKey('c')]);

        expect($signer->verifies($message, $signature))->toBeFalse();
    })->with([
        'an unknown key' => ['message', hmacExpected(hmacTestKey('x'), 'message')],
        'a changed message' => ['message changed', hmacExpected(hmacTestKey('a'), 'message')],
        'another purpose' => ['message', hmacExpected(hmacTestKey('a'), 'message', 'marko-other-purpose')],
        'an empty signature' => ['message', ''],
        'a signature cut short' => ['message', substr(hmacExpected(hmacTestKey('a'), 'message'), 0, 63)],
        'a key removed from the list' => ['message', hmacExpected(hmacTestKey('d'), 'message')],
    ]);

    it('verifies a signature of the current key and of each previous key', function (
        string $signingKey,
        array $previousKeys,
    ): void {
        $signer = hmacSigner(hmacTestKey('a'), $previousKeys);

        expect($signer->verifies('message', hmacExpected($signingKey, 'message')))->toBeTrue();
    })->with([
        'the current key' => [hmacTestKey('a'), [hmacTestKey('b'), hmacTestKey('c')]],
        'the first previous key' => [hmacTestKey('b'), [hmacTestKey('b'), hmacTestKey('c')]],
        'the second previous key' => [hmacTestKey('c'), [hmacTestKey('b'), hmacTestKey('c')]],
        'a previous key of 16 bytes' => [hmacTestKey('e', 16), [hmacTestKey('b'), hmacTestKey('e', 16)]],
        'a previous key listed twice that equals the current key' => [
            hmacTestKey('a'),
            [hmacTestKey('a'), hmacTestKey('a')],
        ],
    ]);

    it('refuses to work with an empty current key', function (
        Closure $operation,
    ): void {
        $signer = hmacSigner('', [hmacTestKey('b')]);

        expect(fn () => $operation($signer))
            ->toThrow(EncryptionException::class, EncryptionException::emptySigningKey()->getMessage());
    })->with([
        'sign' => [fn (HmacSigner $signer) => $signer->sign('message')],
        'verify a signature of a previous key' => [
            fn (HmacSigner $signer) => $signer->verifies('message', hmacExpected(hmacTestKey('b'), 'message')),
        ],
        'verify a signature made with the empty key' => [
            fn (HmacSigner $signer) => $signer->verifies('message', hmacSignatureOfKeyText('', 'message')),
        ],
    ]);

    it('refuses to work with a malformed previous key', function (
        mixed $malformed,
        EncryptionException $expected,
    ): void {
        $signer = hmacSigner(hmacTestKey('a'), [hmacTestKey('b'), $malformed]);
        $ofMalformedKey = is_string($malformed)
            ? hmacSignatureOfKeyText($malformed, 'message')
            : hmacExpected(hmacTestKey('x'), 'message');

        $operations = [
            'sign' => fn () => $signer->sign('message'),
            'a signature of the malformed key' => fn () => $signer->verifies('message', $ofMalformedKey),
            'a signature of the current key' => fn () => $signer->verifies(
                'message',
                hmacExpected(hmacTestKey('a'), 'message'),
            ),
            'a signature no key made' => fn () => $signer->verifies(
                'message',
                hmacExpected(hmacTestKey('x'), 'message'),
            ),
        ];

        foreach ($operations as $operation) {
            $thrown = hmacThrown($operation);

            expect($thrown)->toBeInstanceOf(EncryptionException::class)
                ->and($thrown?->getMessage())->toBe($expected->getMessage());

            if (is_string($malformed)) {
                expect($thrown?->getMessage())->toContain('index 1');
            }

            if (
                is_string($malformed)
                && $malformed !== ''
            ) {
                expect($thrown?->getMessage() . $thrown?->getContext() . $thrown?->getSuggestion())
                    ->not->toContain($malformed);
            }
        }
    })->with([
        'an empty string' => ['', EncryptionException::malformedPreviousSigningKey(1)],
        'only spaces' => ['   ', EncryptionException::malformedPreviousSigningKey(1)],
        'not base64' => ['not base64 !!', EncryptionException::malformedPreviousSigningKey(1)],
        'long enough once its stray character is dropped' => [
            hmacTestKey('g') . '!',
            EncryptionException::malformedPreviousSigningKey(1),
        ],
        'base64 of 15 bytes' => [hmacTestKey('f', 15), EncryptionException::malformedPreviousSigningKey(1)],
        'an entry that is not a string' => [42, EncryptionException::invalidPreviousKeys()],
    ]);
});
