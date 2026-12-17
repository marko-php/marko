<?php

declare(strict_types=1);

namespace Marko\Database\MySql\Tests\Integration;

use Marko\Core\Contracts\ResettableInterface;
use Marko\Database\Connection\TransactionInterface;
use Marko\Database\MySql\Connection\MySqlConnection;
use Marko\Database\MySql\Tests\Fixtures\IntegrationDatabase;
use Marko\Database\MySql\Tests\Fixtures\SharedConnection\Account;
use Marko\Database\MySql\Tests\Fixtures\SharedConnection\AccountRepository;
use Marko\Database\MySql\Tests\Fixtures\SharedConnection\SharedConnectionContainer;
use RuntimeException;

/*
 * Runs against a real MySQL or MariaDB server (see SharedConnectionTransactionTest for the variables).
 * An entity saved in a transaction that is rolled back must be saved again by the next save(). The
 * retry tests use a real deadlock: the conflict comes after a successful save, from another statement
 * on another row, so the save took its snapshot before the transaction failed.
 *
 * A test never leaves a transaction open: DROP TABLE in afterEach would wait for it.
 */

/**
 * The second session of a deadlock, in its own process (one PHP process can only wait on one connection
 * at a time). It updates the rows 2 to 49 in a transaction, and, once released, the row 1.
 *
 * @return array{process: resource, pipes: array<int, resource>}
 */
function rollbackStartContender(): array
{
    $process = proc_open(
        [
            PHP_BINARY,
            dirname(__DIR__) . '/Fixtures/Concurrency/deadlock-contender.php',
            "UPDATE shared_accounts SET name = CONCAT(name, 'x') WHERE id BETWEEN 2 AND 49",
            "UPDATE shared_accounts SET name = CONCAT(name, 'x') WHERE id = 1",
        ],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );

    if (!is_resource($process)) {
        throw new RuntimeException('Could not start the contender process');
    }

    $locked = trim((string) fgets($pipes[1]));

    if (preg_match('/^locked \d+$/', $locked) !== 1) {
        throw new RuntimeException('Contender failed: ' . $locked . stream_get_contents($pipes[2]));
    }

    fwrite($pipes[0], "go\n");
    fflush($pipes[0]);

    return ['process' => $process, 'pipes' => $pipes];
}

/**
 * Wait for the contender to finish and return what it printed: "committed", or the class of the
 * exception that stopped it.
 *
 * @param array{process: resource, pipes: array<int, resource>} $contender
 */
function rollbackFinishContender(
    array $contender,
): string {
    $output = trim((string) stream_get_contents($contender['pipes'][1]));
    $errors = (string) stream_get_contents($contender['pipes'][2]);

    foreach ($contender['pipes'] as $pipe) {
        fclose($pipe);
    }

    proc_close($contender['process']);

    if ($errors !== '') {
        throw new RuntimeException("Contender failed: $errors");
    }

    return $output;
}

/**
 * Deadlock this session with the contender, after it saved something: it holds row 1, the contender
 * holds row 2 and waits for row 1, and it asks for row 2. InnoDB rolls this session back, the smaller one.
 *
 * @param-out string $outcome What the contender printed, set even when the deadlock throws
 */
function rollbackDeadlock(
    MySqlConnection $connection,
    ?string &$outcome,
): void {
    $connection->execute("UPDATE shared_accounts SET name = 'Locked' WHERE id = 1");
    $contender = rollbackStartContender();

    try {
        $connection->execute("UPDATE shared_accounts SET name = 'Wanted' WHERE id = 2");
    } finally {
        $outcome = rollbackFinishContender($contender);
    }
}

/**
 * Run the callback in a transaction and roll it back.
 */
function rollbackRolledBack(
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
function rollbackAccountNames(
    MySqlConnection $observer,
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

    $this->observer = new MySqlConnection($config);
    $this->observer->execute('DROP TABLE IF EXISTS shared_accounts, shared_audit_entries');
    $this->observer->execute(
        'CREATE TABLE shared_accounts (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(255) NOT NULL)',
    );
    $this->observer->execute("INSERT INTO shared_accounts (id, name) VALUES (1, 'Ada'), (2, 'Grace')");

    // The rows 10 to 49 let the contender change far more rows than the session under test, so InnoDB
    // picks that session (the smaller transaction) as the deadlock victim. The row 1000 ends the
    // contender's range, so it never waits on a row inserted above it.
    $filler = implode(', ', array_map(fn (int $id): string => "($id, 'Filler')", [...range(10, 49), 1000]));
    $this->observer->execute("INSERT INTO shared_accounts (id, name) VALUES $filler");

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

describe('MySQL saving an entity after its transaction was rolled back', function (): void {
    it('inserts an entity built outside the callback when the transaction is retried', function (): void {
        $account = new Account();
        $account->name = 'Retried';
        $attempts = 0;
        $contenderOutcome = null;

        $this->transaction->transaction(function () use ($account, &$attempts, &$contenderOutcome): void {
            $attempts++;
            $this->accounts->save($account);

            if ($attempts === 1) {
                rollbackDeadlock($this->connection, $contenderOutcome);
            }
        }, attempts: 3, backoff: 0);

        $rows = $this->observer->query("SELECT id FROM shared_accounts WHERE name = 'Retried'");

        expect($attempts)->toBe(2)
            ->and($contenderOutcome)->toBe('committed')
            ->and($rows)->toBe([['id' => $account->id]])
            ->and($account->id)->not->toBeNull();
    });

    it('writes a change to a loaded entity when the transaction is retried', function (): void {
        /** @var Account $account */
        $account = $this->accounts->find(1);
        $account->name = 'Changed';
        $attempts = 0;
        $contenderOutcome = null;

        $this->transaction->transaction(function () use ($account, &$attempts, &$contenderOutcome): void {
            $attempts++;
            $this->accounts->save($account);

            if ($attempts === 1) {
                rollbackDeadlock($this->connection, $contenderOutcome);
            }
        }, attempts: 3, backoff: 0);

        expect($attempts)->toBe(2)
            ->and($contenderOutcome)->toBe('committed')
            ->and(rollbackAccountNames($this->observer, 'id = 1'))->toBe(['Changed']);
    });

    it('restores the entities of a rolled-back insertBatch', function (): void {
        $first = new Account();
        $first->name = 'First';
        $second = new Account();
        $second->name = 'Second';

        rollbackRolledBack($this->transaction, fn () => $this->accounts->insertBatch([$first, $second]));
        $keysInBetween = [$first->id, $second->id];

        $this->accounts->save($first);
        $this->accounts->save($second);

        expect($keysInBetween)->toBe([null, null])
            ->and(rollbackAccountNames($this->observer, "name IN ('First', 'Second')"))->toBe(['First', 'Second']);
    });

    it('restores an entity saved in a released savepoint when the outer transaction rolls back', function (): void {
        $account = new Account();
        $account->name = 'Nested';

        rollbackRolledBack(
            $this->transaction,
            fn () => $this->transaction->transaction(fn () => $this->accounts->save($account)),
        );
        $keyInBetween = $account->id;

        $this->accounts->save($account);

        expect($keyInBetween)->toBeNull()
            ->and(rollbackAccountNames($this->observer, "name = 'Nested'"))->toBe(['Nested']);
    });
});
