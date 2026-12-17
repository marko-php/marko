<?php

declare(strict_types=1);

use Marko\Encryption\Config\EncryptionConfig;
use Marko\Queue\JobEnvelope;
use Marko\Queue\Tests\Fixtures\StoredJob;
use Marko\Queue\Tests\Fixtures\StoredJobPayloads;
use Marko\Testing\Fake\FakeConfigRepository;

/*
 * The payloads are the literal strings StoredJobPayloads captured from the release before job delays became
 * Time\Duration. They are never built with serialize() here.
 */

beforeEach(function (): void {
    StoredJob::$handled = [];
});

function storedQueueJobEnvelope(): JobEnvelope
{
    return new JobEnvelope(new EncryptionConfig(new FakeConfigRepository([
        'encryption.key' => StoredJobPayloads::ENCRYPTION_KEY,
        'encryption.previous_keys' => [],
    ])));
}

test('it loads a job stored before the upgrade and serializes it back to the same payload', function (
    string $payload,
    string $behaviour,
): void {
    $envelope = storedQueueJobEnvelope();

    $job = StoredJob::unserialize($envelope->verifyAndUnwrap($payload));

    expect($job)->toBeInstanceOf(StoredJob::class)
        ->and($job->id)->toBe(StoredJobPayloads::ID)
        ->and($job->behaviour)->toBe($behaviour)
        ->and($job->attempts)->toBe(1)
        ->and($job->timeout)->toBe(45)
        ->and($job->backoff)->toBe([5, 30, 120])
        ->and($job->releaseDelay)->toBe(30)
        ->and($envelope->wrap($job->serialize()))->toBe($payload);
})->with([
    'succeeds' => [StoredJobPayloads::SUCCEEDS, StoredJob::SUCCEEDS],
    'throws' => [StoredJobPayloads::THROWS, StoredJob::THROWS],
    'releases' => [StoredJobPayloads::RELEASES, StoredJob::RELEASES],
]);
