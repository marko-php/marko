<?php

declare(strict_types=1);

use Marko\Encryption\Config\EncryptionConfig;
use Marko\Encryption\Exceptions\EncryptionException;
use Marko\Queue\Exceptions\SerializationException;
use Marko\Queue\JobEnvelope;
use Marko\Queue\Tests\Fixtures\PrivatePropertyJob;
use Marko\Testing\Fake\FakeConfigRepository;

function jobEnvelopeSubkey(
    string $key = 'test-key-for-hmac-verification',
): string {
    return hash_hkdf('sha256', $key, 32, 'marko-queue-envelope');
}

/**
 * @param list<string> $previousKeys
 */
function createJobEnvelope(
    string $key = 'test-key-for-hmac-verification',
    array $previousKeys = [],
): JobEnvelope {
    $config = new EncryptionConfig(
        new FakeConfigRepository(['encryption.key' => $key, 'encryption.previous_keys' => $previousKeys]),
    );

    return new JobEnvelope($config);
}

describe('JobEnvelope', function (): void {
    it('unwraps a job signed with a previous key', function (): void {
        $oldKey = base64_encode(str_repeat('o', 32));
        $newKey = base64_encode(str_repeat('n', 32));
        $wrapped = createJobEnvelope(key: $oldKey)->wrap('O:8:"TestJob":0:{}');

        expect(createJobEnvelope(key: $newKey, previousKeys: [$oldKey])->verifyAndUnwrap($wrapped))
            ->toBe('O:8:"TestJob":0:{}');
    });

    it('wraps with the current key while previous keys are set', function (): void {
        $oldKey = base64_encode(str_repeat('o', 32));
        $newKey = base64_encode(str_repeat('n', 32));
        $wrapped = createJobEnvelope(key: $newKey, previousKeys: [$oldKey])->wrap('O:8:"TestJob":0:{}');

        expect(createJobEnvelope(key: $newKey)->verifyAndUnwrap($wrapped))->toBe('O:8:"TestJob":0:{}')
            ->and(fn () => createJobEnvelope(key: $oldKey)->verifyAndUnwrap($wrapped))
            ->toThrow(SerializationException::class, 'HMAC signature does not match');
    });

    it('refuses a job signed with a key that is no longer listed', function (): void {
        $oldKey = base64_encode(str_repeat('o', 32));
        $newKey = base64_encode(str_repeat('n', 32));
        $otherKey = base64_encode(str_repeat('x', 32));
        $wrapped = createJobEnvelope(key: $oldKey)->wrap('O:8:"TestJob":0:{}');

        expect(fn () => createJobEnvelope(key: $newKey, previousKeys: [$otherKey])->verifyAndUnwrap($wrapped))
            ->toThrow(SerializationException::class, 'HMAC signature does not match');
    });

    it('throws its own exception for a malformed previous key', function (string $malformed): void {
        $key = base64_encode(str_repeat('n', 32));
        $envelope = createJobEnvelope(key: $key, previousKeys: [base64_encode(str_repeat('o', 32)), $malformed]);
        $signedWithCurrent = createJobEnvelope(key: $key)->wrap('O:8:"TestJob":0:{}');
        $cause = EncryptionException::malformedPreviousSigningKey(1);
        $assertKeyError = function (callable $call) use ($cause): void {
            try {
                $call();
                $this->fail('A malformed previous key must throw');
            } catch (SerializationException $e) {
                expect($e->getMessage())->toBe($cause->getMessage())
                    ->and($e->getContext())->toBe($cause->getContext())
                    ->and($e->getSuggestion())->toBe($cause->getSuggestion())
                    ->and($e->getPrevious())->toBeInstanceOf(EncryptionException::class)
                    ->and($e->getMessage())->not->toContain('HMAC signature does not match');
            }
        };

        $assertKeyError(fn () => $envelope->wrap('O:8:"TestJob":0:{}'));
        $assertKeyError(fn () => $envelope->verifyAndUnwrap($signedWithCurrent));
        $assertKeyError(fn () => $envelope->verifyAndUnwrap('no separator here'));
    })->with([
        'empty' => [''],
        'not base64' => ['not*base64*at*all!'],
        'too short' => [base64_encode('short')],
    ]);

    it('names the previous keys setting in the signature mismatch suggestion', function (): void {
        expect(SerializationException::signatureMismatch()->getSuggestion())
            ->toContain('ENCRYPTION_PREVIOUS_KEYS');
    });

    it('wraps a serialized job in an HMAC-signed envelope', function (): void {
        $envelope = createJobEnvelope();
        $serialized = 'O:8:"TestJob":1:{s:7:"message";s:4:"test";}';

        $wrapped = $envelope->wrap($serialized);

        expect($wrapped)->toBeString()
            ->and($wrapped[64])->toBe('.');
    });

    it('wraps payloads in the b64 envelope format', function (): void {
        $envelope = createJobEnvelope();
        $serialized = 'O:8:"TestJob":1:{s:7:"message";s:4:"test";}';
        $body = 'b64:' . base64_encode($serialized);

        $wrapped = $envelope->wrap($serialized);

        expect(substr($wrapped, 65))->toBe($body)
            ->and(substr($wrapped, 0, 64))->toBe(hash_hmac('sha256', $body, jobEnvelopeSubkey()));
    });

    it('produces envelopes without NUL bytes for objects with private and protected properties', function (): void {
        $envelope = createJobEnvelope();
        $serialized = serialize(new PrivatePropertyJob('secret', 'shared'));

        expect(str_contains($serialized, "\0"))->toBeTrue()
            ->and(str_contains($envelope->wrap($serialized), "\0"))->toBeFalse();
    });

    it('round-trips a new-format envelope back to the original serialized bytes', function (): void {
        $envelope = createJobEnvelope();
        $serialized = serialize(new PrivatePropertyJob('secret', 'shared'));

        expect($envelope->verifyAndUnwrap($envelope->wrap($serialized)))->toBe($serialized);
    });

    it('signs with an HKDF subkey rather than the raw app encryption key', function (): void {
        $envelope = createJobEnvelope();
        $body = 'b64:' . base64_encode('O:8:"TestJob":0:{}');
        $signedWithRawKey = hash_hmac('sha256', $body, 'test-key-for-hmac-verification') . '.' . $body;

        expect(jobEnvelopeSubkey())->not->toBe('test-key-for-hmac-verification')
            ->and(fn () => $envelope->verifyAndUnwrap($signedWithRawKey))
            ->toThrow(SerializationException::class, 'HMAC signature does not match');
    });

    it('derives a subkey that differs from the cache signer subkey for the same app key', function (): void {
        expect(jobEnvelopeSubkey())
            ->not->toBe(hash_hkdf('sha256', 'test-key-for-hmac-verification', 32, 'marko-cache-signer'))
            ->and(JobEnvelope::KEY_PURPOSE)->toBe('marko-queue-envelope');
    });

    it('names the command that generates the key in the empty key suggestion', function (): void {
        expect(SerializationException::emptySigningKey()->getSuggestion())
            ->toContain('ENCRYPTION_KEY')
            ->toContain('marko encryption:key --write');
    });

    it('rejects a correctly signed body that lacks the b64 marker', function (): void {
        $envelope = createJobEnvelope();
        $serialized = serialize(new PrivatePropertyJob('secret', 'shared'));
        $raw = hash_hmac('sha256', $serialized, jobEnvelopeSubkey()) . '.' . $serialized;

        expect(fn () => $envelope->verifyAndUnwrap($raw))
            ->toThrow(SerializationException::class, 'Invalid job data');
    });

    it('rejects a new-format envelope whose base64 was tampered with', function (): void {
        $envelope = createJobEnvelope();
        $wrapped = $envelope->wrap('O:8:"TestJob":1:{s:7:"message";s:4:"test";}');
        $tampered = substr($wrapped, 0, 69) . base64_encode('O:7:"EvilJob":0:{}');

        expect(fn () => $envelope->verifyAndUnwrap($tampered))
            ->toThrow(SerializationException::class);
    });

    it(
        'rejects a new-format envelope whose b64 body is not valid base64 even with a valid signature',
        function (): void {
            $envelope = createJobEnvelope();
            $body = 'b64:not*valid*base64!';
            $forged = hash_hmac('sha256', $body, jobEnvelopeSubkey()) . '.' . $body;

            expect(fn () => $envelope->verifyAndUnwrap($forged))
                ->toThrow(SerializationException::class, 'Invalid job data');
        },
    );

    it('verifies and unwraps a legitimately signed envelope', function (): void {
        $envelope = createJobEnvelope();
        $serialized = 'O:8:"TestJob":1:{s:7:"message";s:4:"test";}';

        $wrapped = $envelope->wrap($serialized);
        $unwrapped = $envelope->verifyAndUnwrap($wrapped);

        expect($unwrapped)->toBe($serialized);
    });

    it('throws SerializationException when the envelope HMAC does not verify', function (): void {
        $envelope = createJobEnvelope();
        $fakeHmac = str_repeat('a', 64);
        $payload = $fakeHmac . '.O:8:"TestJob":1:{s:7:"message";s:4:"test";}';

        expect(fn () => $envelope->verifyAndUnwrap($payload))
            ->toThrow(SerializationException::class);
    });

    it('refuses to unwrap a payload that has been tampered with', function (): void {
        $envelope = createJobEnvelope();
        $serialized = 'O:8:"TestJob":1:{s:7:"message";s:4:"test";}';

        $wrapped = $envelope->wrap($serialized);

        // Tamper with the payload part (after the HMAC)
        $tampered = substr($wrapped, 0, 65) . 'O:8:"EvilJob":0:{}';

        expect(fn () => $envelope->verifyAndUnwrap($tampered))
            ->toThrow(SerializationException::class);
    });

    it('throws loudly when the signing key is empty', function (): void {
        $envelope = createJobEnvelope(key: '');

        expect(fn () => $envelope->wrap('O:8:"TestJob":0:{}'))
            ->toThrow(SerializationException::class);
    });
});
