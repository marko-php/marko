<?php

declare(strict_types=1);

namespace Marko\Authentication\Database\Tests\Integration\MySql;

use Marko\Authentication\Database\Tests\Fixtures\RememberTokenTable;
use Marko\Authentication\Token\RememberTokenRecord;
use Marko\Database\MySql\Connection\MySqlConnection;
use Marko\Database\MySql\Introspection\MySqlIntrospector;
use Marko\Database\MySql\Sql\MySqlGenerator;
use Marko\Database\MySql\Tests\Fixtures\IntegrationDatabase;
use Marko\Testing\Fake\FakeClock;

/*
 * RememberTokenRepository against a real MySQL server; CI also runs this directory against MariaDB. The
 * remember_tokens table is built from the RememberToken entity through MySqlGenerator, as db:migrate builds it.
 * Settings come from the database-mysql IntegrationDatabase fixture (MARKO_TEST_MYSQL_*); the tests skip without
 * MARKO_TEST_MYSQL_HOST and fail instead with MARKO_INTEGRATION_REQUIRED set. The tests create and drop the
 * remember_tokens table.
 */

pest()->group('integration-services');

beforeEach(function (): void {
    $config = IntegrationDatabase::config();

    if ($config === null) {
        $this->markTestSkipped(IntegrationDatabase::SKIP_REASON);
    }

    $this->database = $config->database;
    $this->connection = new MySqlConnection($config);
    $this->clock = new FakeClock('2026-03-01 09:00:00');
    RememberTokenTable::drop($this->connection);
    RememberTokenTable::create($this->connection, new MySqlGenerator());
    $this->repository = RememberTokenTable::repository($this->connection, $this->clock);
});

afterEach(function (): void {
    if (isset($this->connection)) {
        RememberTokenTable::drop($this->connection);
        $this->connection->disconnect();
    }
});

describe('RememberTokenRepository on MySQL', function (): void {
    it('stores a device token and finds it by guard and selector', function (): void {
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
    });

    it('rotates the validator only while the current hash still matches', function (): void {
        $this->repository->store(RememberTokenTable::record('abc', $this->clock->now()->modify('+1 day')));
        $current = hash('sha256', 'validator-abc');

        $first = $this->repository->rotateValidator('admin', 'abc', $current, 'new-hash');
        $second = $this->repository->rotateValidator('admin', 'abc', $current, 'other-hash');

        expect($first)->toBeTrue()
            ->and($second)->toBeFalse()
            ->and($this->repository->findBySelector('admin', 'abc')->validatorHash)->toBe('new-hash');
    });

    it('deletes every token of one user on a guard except the kept selector', function (): void {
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
    });

    it('purges only expired tokens and counts them', function (): void {
        $this->repository->store(RememberTokenTable::record('expired', $this->clock->now()->modify('-1 second')));
        $this->repository->store(RememberTokenTable::record('expiring-now', $this->clock->now()));
        $this->repository->store(RememberTokenTable::record('live', $this->clock->now()->modify('+1 minute')));

        expect($this->repository->clearExpiredTokens())->toBe(2)
            ->and($this->repository->findBySelector('admin', 'expired'))->toBeNull()
            ->and($this->repository->findBySelector('admin', 'expiring-now'))->toBeNull()
            ->and($this->repository->findBySelector('admin', 'live'))->not->toBeNull();
    });

    it('creates a table that diffs as empty against the entity', function (): void {
        $diff = RememberTokenTable::diff(new MySqlIntrospector($this->connection, $this->database));

        expect(new MySqlGenerator()->generateUp($diff))->toBeEmpty();
    });
});
