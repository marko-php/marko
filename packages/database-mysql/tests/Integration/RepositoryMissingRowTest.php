<?php

declare(strict_types=1);

namespace Marko\Database\MySql\Tests\Integration;

use Marko\Core\Contracts\ResettableInterface;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Connection\TransactionInterface;
use Marko\Database\Exceptions\EntityRowMissingException;
use Marko\Database\Exceptions\RepositoryException;
use Marko\Database\Exceptions\SerializationFailureException;
use Marko\Database\MySql\Connection\MySqlConnection;
use Marko\Database\MySql\Tests\Fixtures\IntegrationDatabase;
use Marko\Database\MySql\Tests\Fixtures\SharedConnection\Account;
use Marko\Database\MySql\Tests\Fixtures\SharedConnection\AccountRepository;
use Marko\Database\MySql\Tests\Fixtures\SharedConnection\SharedConnectionContainer;

/*
 * Runs against a real MySQL or MariaDB server (see SharedConnectionTransactionTest for the variables).
 * Saving an entity whose row is gone must throw EntityRowMissingException. A REPEATABLE READ transaction
 * reads its snapshot with a plain SELECT, while the UPDATE reads current data, so the existence check has
 * to be a locking read. MariaDB 11.8 (innodb_snapshot_isolation=ON) fails the UPDATE itself with 1020.
 *
 * A test never leaves a transaction open: DROP TABLE in afterEach would wait for it.
 */

/**
 * Whether the server fails an UPDATE of a row changed or deleted after the snapshot (MariaDB 11.8+).
 */
function missingRowSnapshotIsolation(
    ConnectionInterface $connection,
): bool {
    $rows = $connection->query("SHOW VARIABLES LIKE 'innodb_snapshot_isolation'");

    return strtoupper((string) ($rows[0]['Value'] ?? '')) === 'ON';
}

/**
 * Load an account, delete its row through the observer, then change the loaded entity.
 */
function missingRowDeletedAccount(
    AccountRepository $accounts,
    MySqlConnection $observer,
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
function missingRowNames(
    MySqlConnection $observer,
): array {
    return array_column($observer->query('SELECT id, name FROM shared_accounts ORDER BY id'), 'name', 'id');
}

pest()->group('integration-services');

beforeEach(function (): void {
    $config = IntegrationDatabase::config();

    if ($config === null) {
        $this->markTestSkipped(IntegrationDatabase::SKIP_REASON);
    }

    $this->observer = new MySqlConnection($config);
    $this->observer->execute('DROP TABLE IF EXISTS shared_accounts, shared_audit_entries');
    $this->observer->execute(
        'CREATE TABLE shared_accounts (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(255) NOT NULL)',
    );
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
        $this->observer->disconnect();
    }
});

describe('MySQL saving an entity whose row is gone', function (): void {
    it('throws when another connection deleted the row after the transaction read it', function (): void {
        $run = fn () => $this->transaction->transaction(function (): void {
            /** @var Account $account */
            $account = $this->accounts->find(1);
            $this->observer->execute('DELETE FROM shared_accounts WHERE id = 1');
            $account->name = 'Changed';
            $this->accounts->save($account);
        });

        $expected = missingRowSnapshotIsolation($this->connection)
            ? SerializationFailureException::class
            : EntityRowMissingException::class;

        expect($run)->toThrow($expected);
    });

    it('does not throw when the update matches a row but changes nothing', function (): void {
        $save = function (): void {
            $account = new Account();
            $account->id = 1;
            $account->name = 'Ada';
            $this->accounts->save($account);
        };

        $save();
        $this->transaction->transaction($save);

        expect(missingRowNames($this->observer))->toBe([1 => 'Ada', 2 => 'Grace']);
    });

    it('throws when the row of a loaded entity was deleted', function (): void {
        $outside = missingRowDeletedAccount($this->accounts, $this->observer, 1);
        $inside = missingRowDeletedAccount($this->accounts, $this->observer, 2);

        $saveOutside = fn () => $this->accounts->save($outside);
        $saveInside = fn () => $this->transaction->transaction(fn () => $this->accounts->save($inside));

        expect($saveOutside)->toThrow(EntityRowMissingException::class)
            ->and($saveInside)->toThrow(EntityRowMissingException::class);
    });

    it('throws when the primary key of a loaded entity was changed', function (): void {
        /** @var Account $account */
        $account = $this->accounts->find(1);
        $account->id = 2;
        $account->name = 'Changed';

        $save = fn () => $this->accounts->save($account);

        expect($save)->toThrow(RepositoryException::class)
            ->and(missingRowNames($this->observer))->toBe([1 => 'Ada', 2 => 'Grace']);
    });
});
