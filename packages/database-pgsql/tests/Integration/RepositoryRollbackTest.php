<?php

declare(strict_types=1);

namespace Marko\Database\PgSql\Tests\Integration;

use Marko\Core\Contracts\ResettableInterface;
use Marko\Database\Connection\TransactionInterface;
use Marko\Database\PgSql\Connection\PgSqlConnection;
use Marko\Database\PgSql\Tests\Fixtures\IntegrationDatabase;
use Marko\Database\PgSql\Tests\Fixtures\SharedConnection\Account;
use Marko\Database\PgSql\Tests\Fixtures\SharedConnection\AccountRepository;
use Marko\Database\PgSql\Tests\Fixtures\SharedConnection\SharedConnectionContainer;
use RuntimeException;

/*
 * Runs against a real PostgreSQL server (see SharedConnectionTransactionTest for the variables).
 * An entity saved in a transaction that is rolled back must be saved again by the next save(). The
 * retry tests use a real serialization failure (SQLSTATE 40001): the conflict comes after a successful
 * save, from another statement on another row, so the save took its snapshot before the transaction failed.
 *
 * A test never leaves a transaction open: DROP TABLE in afterEach would wait for it.
 */

/**
 * Fail the running transaction with a serialization failure, after it saved something: it reads row 2 in
 * a REPEATABLE READ snapshot, the observer changes and commits that row, and the transaction updates it.
 * Does nothing when $conflict is false (a retry).
 */
function pgsqlRollbackSerializationFailure(
    PgSqlConnection $connection,
    PgSqlConnection $observer,
    callable $save,
    bool $conflict,
): void {
    $connection->execute('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $connection->query('SELECT name FROM shared_accounts WHERE id = 2');

    if ($conflict) {
        $observer->execute("UPDATE shared_accounts SET name = 'Changed by observer' WHERE id = 2");
    }

    $save();

    if ($conflict) {
        $connection->execute("UPDATE shared_accounts SET name = 'Wanted' WHERE id = 2");
    }
}

/**
 * Run the callback in a transaction and roll it back.
 */
function pgsqlRollbackRolledBack(
    TransactionInterface $transaction,
    callable $callback,
): void {
    try {
        $transaction->transaction(function () use ($callback): never {
            $callback();

            throw new RuntimeException('roll back');
        });
    } catch (RuntimeException) {
        // The transaction is rolled back
    }
}

/**
 * @return list<string>
 */
function pgsqlRollbackAccountNames(
    PgSqlConnection $observer,
    string $where,
): array {
    return array_column($observer->query("SELECT name FROM shared_accounts WHERE $where ORDER BY id"), 'name');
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
    $this->observer->execute("INSERT INTO shared_accounts (name) VALUES ('Ada'), ('Grace'), ('Linus')");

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
        $this->observer->disconnect();
    }
});

describe('PostgreSQL saving an entity after its transaction was rolled back', function (): void {
    it('inserts an entity built outside the callback when the transaction is retried', function (): void {
        $account = new Account();
        $account->name = 'Retried';
        $attempts = 0;

        $this->transaction->transaction(function () use ($account, &$attempts): void {
            $attempts++;

            pgsqlRollbackSerializationFailure(
                $this->connection,
                $this->observer,
                fn () => $this->accounts->save($account),
                conflict: $attempts === 1,
            );
        }, attempts: 3, backoff: 0);

        $rows = $this->observer->query("SELECT id FROM shared_accounts WHERE name = 'Retried'");

        expect($attempts)->toBe(2)
            ->and($rows)->toBe([['id' => $account->id]])
            ->and($account->id)->not->toBeNull();
    });

    it('writes a change to a loaded entity when the transaction is retried', function (): void {
        /** @var Account $account */
        $account = $this->accounts->find(3);
        $account->name = 'Changed';
        $attempts = 0;

        $this->transaction->transaction(function () use ($account, &$attempts): void {
            $attempts++;

            pgsqlRollbackSerializationFailure(
                $this->connection,
                $this->observer,
                fn () => $this->accounts->save($account),
                conflict: $attempts === 1,
            );
        }, attempts: 3, backoff: 0);

        expect($attempts)->toBe(2)
            ->and(pgsqlRollbackAccountNames($this->observer, 'id = 3'))->toBe(['Changed']);
    });

    it('restores the entities of a rolled-back insertBatch', function (): void {
        $first = new Account();
        $first->name = 'First';
        $second = new Account();
        $second->name = 'Second';

        pgsqlRollbackRolledBack($this->transaction, fn () => $this->accounts->insertBatch([$first, $second]));
        $keysInBetween = [$first->id, $second->id];

        $this->accounts->save($first);
        $this->accounts->save($second);

        expect($keysInBetween)->toBe([null, null])
            ->and(pgsqlRollbackAccountNames($this->observer, "name IN ('First', 'Second')"))->toBe(
                ['First', 'Second'],
            );
    });

    it('restores an entity saved in a released savepoint when the outer transaction rolls back', function (): void {
        $account = new Account();
        $account->name = 'Nested';

        pgsqlRollbackRolledBack(
            $this->transaction,
            fn () => $this->transaction->transaction(fn () => $this->accounts->save($account)),
        );
        $keyInBetween = $account->id;

        $this->accounts->save($account);

        expect($keyInBetween)->toBeNull()
            ->and(pgsqlRollbackAccountNames($this->observer, "name = 'Nested'"))->toBe(['Nested']);
    });
});
