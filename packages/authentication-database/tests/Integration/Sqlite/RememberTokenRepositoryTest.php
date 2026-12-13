<?php

declare(strict_types=1);

namespace Marko\Authentication\Database\Tests\Integration\Sqlite;

use Marko\Authentication\Database\Tests\Fixtures\RememberTokenTable;
use Marko\Authentication\Token\RememberTokenRecord;
use Marko\Database\Config\DatabaseTimezoneConfig;
use Marko\Database\Sqlite\Introspection\SqliteIntrospector;
use Marko\Database\Sqlite\Sql\SqliteGenerator;
use Marko\Database\Sqlite\Tests\Fixtures\SqliteTestDatabase;
use Marko\Testing\Fake\FakeClock;

/*
 * RememberTokenRepository against a real SQLite connection. The remember_tokens table is built from the
 * RememberToken entity through SqliteGenerator, as db:migrate builds it. Runs in the plain suite on a private temp
 * file or in-memory database, with a FakeClock so expiry is exact.
 */

dataset('remember token sqlite kinds', [SqliteTestDatabase::FILE, SqliteTestDatabase::MEMORY]);

beforeEach(function (): void {
    $this->database = null;
});

afterEach(function (): void {
    $this->database?->dispose();
});

function sqliteRememberTokenFixture(
    object $test,
    string $kind,
): void {
    $test->database = new SqliteTestDatabase($kind);
    $test->clock = new FakeClock('2026-03-01 09:00:00');
    RememberTokenTable::create(
        $test->database->connection,
        new SqliteGenerator(DatabaseTimezoneConfig::fromName('UTC')),
    );
    $test->repository = RememberTokenTable::repository($test->database->connection, $test->clock);
}

it('stores a device token and finds it by guard and selector on sqlite', function (string $kind): void {
    sqliteRememberTokenFixture($this, $kind);
    $expiresAt = $this->clock->now()->modify('+30 days');

    $this->repository->store(RememberTokenTable::record('abc', $expiresAt, userId: 42));

    $found = $this->repository->findBySelector('admin', 'abc');

    expect($found)->toBeInstanceOf(RememberTokenRecord::class)
        ->and($found->userId)->toBe('42')
        ->and($found->validatorHash)->toBe(hash('sha256', 'validator-abc'))
        ->and($found->expiresAt->getTimestamp())->toBe($expiresAt->getTimestamp())
        ->and($found->userAgent)->toBe('Safari on iPhone')
        ->and($this->repository->findBySelector('session', 'abc'))->toBeNull()
        ->and($this->repository->findBySelector('admin', 'missing'))->toBeNull();
})->with('remember token sqlite kinds');

it('rotates the validator only while the current hash still matches on sqlite', function (string $kind): void {
    sqliteRememberTokenFixture($this, $kind);

    $this->repository->store(RememberTokenTable::record('abc', $this->clock->now()->modify('+1 day')));
    $current = hash('sha256', 'validator-abc');

    $first = $this->repository->rotateValidator('admin', 'abc', $current, 'new-hash');
    $second = $this->repository->rotateValidator('admin', 'abc', $current, 'other-hash');

    expect($first)->toBeTrue()
        ->and($second)->toBeFalse()
        ->and($this->repository->findBySelector('admin', 'abc')->validatorHash)->toBe('new-hash');
})->with('remember token sqlite kinds');

it('deletes every token of one user on a guard except the kept selector on sqlite', function (string $kind): void {
    sqliteRememberTokenFixture($this, $kind);

    $expiresAt = $this->clock->now()->modify('+1 day');
    $this->repository->store(RememberTokenTable::record('laptop', $expiresAt, userId: 7));
    $this->repository->store(RememberTokenTable::record('phone', $expiresAt, userId: 7));
    $this->repository->store(RememberTokenTable::record('tablet', $expiresAt, userId: 7));
    $this->repository->store(RememberTokenTable::record('other-user', $expiresAt, userId: 8));
    $this->repository->store(RememberTokenTable::record('other-guard', $expiresAt, guard: 'session', userId: 7));

    $deleted = $this->repository->deleteAllForUser('admin', 7, exceptSelector: 'laptop');

    expect($deleted)->toBe(2)
        ->and($this->repository->findBySelector('admin', 'laptop'))->not->toBeNull()
        ->and($this->repository->findBySelector('admin', 'phone'))->toBeNull()
        ->and($this->repository->findBySelector('admin', 'tablet'))->toBeNull()
        ->and($this->repository->findBySelector('admin', 'other-user'))->not->toBeNull()
        ->and($this->repository->findBySelector('session', 'other-guard'))->not->toBeNull();
})->with('remember token sqlite kinds');

it('purges only expired tokens and counts them on sqlite', function (string $kind): void {
    sqliteRememberTokenFixture($this, $kind);

    $this->repository->store(RememberTokenTable::record('expired', $this->clock->now()->modify('-1 second')));
    $this->repository->store(RememberTokenTable::record('expiring-now', $this->clock->now()));
    $this->repository->store(RememberTokenTable::record('live', $this->clock->now()->modify('+1 minute')));

    expect($this->repository->clearExpiredTokens())->toBe(2)
        ->and($this->repository->findBySelector('admin', 'expired'))->toBeNull()
        ->and($this->repository->findBySelector('admin', 'expiring-now'))->toBeNull()
        ->and($this->repository->findBySelector('admin', 'live'))->not->toBeNull();
})->with('remember token sqlite kinds');

it('creates a table that diffs as empty against the entity on sqlite', function (string $kind): void {
    sqliteRememberTokenFixture($this, $kind);

    $diff = RememberTokenTable::diff(new SqliteIntrospector($this->database->connection));

    expect(new SqliteGenerator(DatabaseTimezoneConfig::fromName('UTC'))->generateUp($diff))->toBeEmpty();
})->with('remember token sqlite kinds');
