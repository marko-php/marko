<?php

declare(strict_types=1);

use Marko\AuthenticationPasskey\Contracts\PasskeyCredentialRepositoryInterface;
use Marko\AuthenticationPasskey\Entity\PasskeyCredential;
use Marko\AuthenticationPasskey\Repository\PasskeyCredentialRepository;
use Marko\AuthenticationPasskey\Tests\Fixtures\PasskeyHarness;
use Marko\AuthenticationPasskey\Tests\Fixtures\ReplicaPasskeyConnection;
use Marko\Database\Entity\EntityHydrator;
use Marko\Database\Entity\EntityMetadataFactory;
use Marko\Database\Exceptions\RepositoryException;
use Marko\Testing\Fake\FakeClock;

function passkeyEntity(
    string $credentialId,
    string $provider = 'users',
    int|string $userId = 7,
): PasskeyCredential {
    $credential = new PasskeyCredential();
    $credential->credentialId = $credentialId;
    $credential->provider = $provider;
    $credential->userId = (string) $userId;
    $credential->name = "Key $credentialId";
    $credential->publicKey = 'pem';
    $credential->signCount = 3;
    $credential->transports = ['usb', 'nfc'];
    $credential->createdAt = new DateTimeImmutable('2026-06-01 12:00:00');

    return $credential;
}

beforeEach(function (): void {
    $this->harness = new PasskeyHarness();
    $this->repository = $this->harness->repository;
});

it('is the module binding for the repository interface', function (): void {
    $module = require dirname(__DIR__, 3) . '/module.php';

    expect($module['bindings'][PasskeyCredentialRepositoryInterface::class])
        ->toBe(PasskeyCredentialRepository::class)
        ->and($this->repository)->toBeInstanceOf(PasskeyCredentialRepositoryInterface::class);
});

it('saves a passkey and finds it again by credential id', function (): void {
    $this->repository->save(passkeyEntity('abc'));

    $found = $this->repository->findByCredentialId('abc');

    expect($found->id)->toBe(1)
        ->and($found->userId)->toBe('7')
        ->and($found->signCount)->toBe(3)
        ->and($found->transports)->toBe(['usb', 'nfc'])
        ->and($found->createdAt->format('Y-m-d H:i:s'))->toBe('2026-06-01 12:00:00')
        ->and($found->lastUsedAt)->toBeNull()
        ->and($this->repository->findByCredentialId('missing'))->toBeNull();
});

it('lists one user\'s passkeys of one provider, oldest first', function (): void {
    $this->repository->save(passkeyEntity('first'));
    $this->repository->save(passkeyEntity('other-user', userId: 8));
    $this->repository->save(passkeyEntity('other-provider', provider: 'admins'));
    $this->repository->save(passkeyEntity('second'));

    expect(
        array_map(fn (PasskeyCredential $passkey) => $passkey->credentialId, $this->repository->forUser('users', 7)),
    )
        ->toBe(['first', 'second'])
        ->and($this->repository->forUser('users', '8'))->toHaveCount(1);
});

it('updates and deletes a passkey', function (): void {
    $passkey = passkeyEntity('abc');
    $this->repository->save($passkey);
    $passkey->signCount = 9;
    $this->repository->save($passkey);

    expect($this->repository->findByCredentialId('abc')->signCount)->toBe(9);

    $this->repository->delete($passkey);

    expect($this->harness->connection->rows())->toBeEmpty();
});

function replicaPasskeyRepository(
    ReplicaPasskeyConnection $connection,
): PasskeyCredentialRepository {
    $metadataFactory = new EntityMetadataFactory();

    return new PasskeyCredentialRepository(
        connection: $connection,
        metadataFactory: $metadataFactory,
        hydrator: new EntityHydrator($metadataFactory),
        clock: new FakeClock('2026-06-01 12:00:00'),
    );
}

it('looks up a credential on the primary when the connection splits reads', function (): void {
    $connection = new ReplicaPasskeyConnection();
    $repository = replicaPasskeyRepository($connection);
    $repository->save(passkeyEntity('abc'));

    expect($repository->findByCredentialId('abc')?->credentialId)->toBe('abc')
        ->and($connection->primaryReads)->toBe(1);
});

it('does not return a passkey that only a stale replica still has', function (): void {
    $connection = new ReplicaPasskeyConnection();
    $metadataFactory = new EntityMetadataFactory();
    new PasskeyCredentialRepository(
        connection: $connection->replica,
        metadataFactory: $metadataFactory,
        hydrator: new EntityHydrator($metadataFactory),
        clock: new FakeClock('2026-06-01 12:00:00'),
    )->save(passkeyEntity('deleted'));

    expect($connection->replica->rows())->toHaveCount(1)
        ->and(replicaPasskeyRepository($connection)->findByCredentialId('deleted'))->toBeNull();
});

it('records a use only when the stored sign count is unchanged', function (): void {
    $passkey = passkeyEntity('abc');
    $this->repository->save($passkey);
    $this->harness->connection->execute('UPDATE passkey_credentials SET sign_count = 8 WHERE id = 1');
    $passkey->signCount = 4;
    $passkey->lastUsedAt = new DateTimeImmutable('2026-06-02 08:30:00');

    expect($this->repository->recordUse($passkey, 3))->toBeFalse()
        ->and($this->harness->connection->rows()[0]['sign_count'])->toBe(8)
        ->and($this->harness->connection->rows()[0]['last_used_at'])->toBeNull();

    $passkey->signCount = 9;

    expect($this->repository->recordUse($passkey, 8))->toBeTrue()
        ->and($this->harness->connection->rows()[0]['sign_count'])->toBe(9)
        ->and($this->harness->connection->rows()[0]['last_used_at'])->toBe('2026-06-02 08:30:00');
});

it('reports a counter-less passkey use as recorded even when no row changed', function (): void {
    $passkey = passkeyEntity('abc');
    $passkey->signCount = 0;
    $this->repository->save($passkey);
    $passkey->lastUsedAt = new DateTimeImmutable('2026-06-02 08:30:00');

    expect($this->repository->recordUse($passkey, 7))->toBeTrue()
        ->and($this->harness->connection->rows()[0]['last_used_at'])->toBeNull();
});

it('throws when the key of a passkey was changed before its use is recorded', function (): void {
    $passkey = passkeyEntity('abc');
    $other = passkeyEntity('other');
    $this->repository->save($passkey);
    $this->repository->save($other);
    $loaded = $this->repository->findByCredentialId('abc');
    $loaded->id = $other->id;
    $loaded->signCount = 4;

    $exception = null;

    try {
        $this->repository->recordUse($loaded, 3);
    } catch (RepositoryException $caught) {
        $exception = $caught;
    }

    expect($exception)->toBeInstanceOf(RepositoryException::class)
        ->and($exception->getMessage())->toContain(PasskeyCredential::class)->toContain('id')
        ->and(array_column($this->harness->connection->rows(), 'sign_count'))->toBe([3, 3]);
});
