<?php

declare(strict_types=1);

namespace Marko\Database\PgSql\Tests\Integration;

use Marko\Core\Contracts\ResettableInterface;
use Marko\Database\Connection\TransactionInterface;
use Marko\Database\Exceptions\EntityRowMissingException;
use Marko\Database\Exceptions\RepositoryException;
use Marko\Database\PgSql\Connection\PgSqlConnection;
use Marko\Database\PgSql\Tests\Fixtures\IntegrationDatabase;
use Marko\Database\PgSql\Tests\Fixtures\SharedConnection\Account;
use Marko\Database\PgSql\Tests\Fixtures\SharedConnection\AccountRepository;
use Marko\Database\PgSql\Tests\Fixtures\SharedConnection\SharedConnectionContainer;

/*
 * Runs against a real PostgreSQL server (see SharedConnectionTransactionTest for the variables). Saving an
 * entity whose row is gone must throw EntityRowMissingException, and an UPDATE that matched a row without
 * changing it (a trigger that skips it) must not.
 *
 * A test never leaves a transaction open: DROP TABLE in afterEach would wait for it.
 */

/**
 * Load an account, delete its row through the observer, then change the loaded entity.
 */
function pgsqlMissingRowDeletedAccount(
    AccountRepository $accounts,
    PgSqlConnection $observer,
    int $id,
): Account {
    /** @var Account $account */
    $account = $accounts->find($id);
    $observer->execute("DELETE FROM shared_accounts WHERE id = $id");
    $account->name = 'Changed';

    return $account;
}

/**
 * @return array<int, string>
 */
function pgsqlMissingRowNames(
    PgSqlConnection $observer,
): array {
    return array_column($observer->query('SELECT id, name FROM shared_accounts ORDER BY id'), 'name', 'id');
}

pest()->group('integration-services');

beforeEach(function (): void {
    $config = IntegrationDatabase::config();

    if ($config === null) {
        $this->markTestSkipped(IntegrationDatabase::SKIP_REASON);
    }

    $this->observer = new PgSqlConnection($config);
    $this->observer->execute('DROP TABLE IF EXISTS shared_accounts, shared_audit_entries');
    $this->observer->execute('CREATE TABLE shared_accounts (id SERIAL PRIMARY KEY, name VARCHAR(255) NOT NULL)');
    $this->observer->execute("INSERT INTO shared_accounts (id, name) VALUES (1, 'Ada'), (2, 'Grace')");

    $container = SharedConnectionContainer::build($config);
    $this->accounts = $container->get(AccountRepository::class);
    $this->connection = $this->accounts->exposedConnection();
    $this->transaction = $container->get(TransactionInterface::class);
});

afterEach(function (): void {
    if (isset($this->connection)) {
        if ($this->connection instanceof ResettableInterface) {
            $this->connection->reset();
        }

        $this->connection->disconnect();
    }

    if (isset($this->observer)) {
        $this->observer->execute('DROP TABLE IF EXISTS shared_accounts');
        $this->observer->execute('DROP FUNCTION IF EXISTS shared_accounts_skip_update()');
        $this->observer->disconnect();
    }
});

describe('PostgreSQL saving an entity whose row is gone', function (): void {
    it('does not throw when the update matches a row but changes nothing', function (): void {
        $save = function (): void {
            $account = new Account();
            $account->id = 1;
            $account->name = 'Ada';
            $this->accounts->save($account);
        };

        $save();
        $this->transaction->transaction($save);

        expect(pgsqlMissingRowNames($this->observer))->toBe([1 => 'Ada', 2 => 'Grace']);
    });

    it('throws when the row of a loaded entity was deleted', function (): void {
        $outside = pgsqlMissingRowDeletedAccount($this->accounts, $this->observer, 1);
        $inside = pgsqlMissingRowDeletedAccount($this->accounts, $this->observer, 2);

        $saveOutside = fn () => $this->accounts->save($outside);
        $saveInside = fn () => $this->transaction->transaction(fn () => $this->accounts->save($inside));

        expect($saveOutside)->toThrow(EntityRowMissingException::class)
            ->and($saveInside)->toThrow(EntityRowMissingException::class);
    });

    it('throws when another connection deleted the row after the transaction read it', function (): void {
        $run = fn () => $this->transaction->transaction(function (): void {
            /** @var Account $account */
            $account = $this->accounts->find(1);
            $this->observer->execute('DELETE FROM shared_accounts WHERE id = 1');
            $account->name = 'Changed';
            $this->accounts->save($account);
        });

        expect($run)->toThrow(EntityRowMissingException::class);
    });

    it('does not throw when a trigger skips the update of an existing row', function (): void {
        $this->observer->execute(
            'CREATE FUNCTION shared_accounts_skip_update() RETURNS trigger AS $$ BEGIN RETURN NULL; END; $$ '
            . 'LANGUAGE plpgsql',
        );
        $this->observer->execute(
            'CREATE TRIGGER shared_accounts_skip_update BEFORE UPDATE ON shared_accounts '
            . 'FOR EACH ROW EXECUTE FUNCTION shared_accounts_skip_update()',
        );

        /** @var Account $account */
        $account = $this->accounts->find(1);
        $account->name = 'Changed';
        $this->accounts->save($account);

        expect(pgsqlMissingRowNames($this->observer))->toBe([1 => 'Ada', 2 => 'Grace']);
    });

    it('throws when the primary key of a loaded entity was changed', function (): void {
        /** @var Account $account */
        $account = $this->accounts->find(1);
        $account->id = 2;
        $account->name = 'Changed';

        $save = fn () => $this->accounts->save($account);

        expect($save)->toThrow(RepositoryException::class)
            ->and(pgsqlMissingRowNames($this->observer))->toBe([1 => 'Ada', 2 => 'Grace']);
    });
});
