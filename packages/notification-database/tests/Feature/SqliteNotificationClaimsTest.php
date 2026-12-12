<?php

declare(strict_types=1);

use Marko\Database\Config\DatabaseConfig;
use Marko\Database\Config\DatabaseTimezoneConfig;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Sqlite\Connection\SqliteConnection;
use Marko\Database\Sqlite\Sql\SqliteGenerator;
use Marko\Database\Sqlite\Tests\Fixtures\SqliteTestDatabase;
use Marko\Notification\Database\Claim\DatabaseNotificationClaimStore;
use Marko\Notification\Database\Tests\Fixtures\ClaimNotifiable;
use Marko\Notification\Database\Tests\Fixtures\ClaimsTable;
use Marko\Testing\Fake\FakeClock;

/*
 * The notification_claims table built from the entity by SqliteGenerator, claimed through
 * DatabaseNotificationClaimStore on a real SQLite connection.
 */

dataset('claim sqlite kinds', [SqliteTestDatabase::FILE, SqliteTestDatabase::MEMORY]);

/**
 * A connection on which another process deletes a claim just before an UPDATE of the claims table runs.
 */
class DeletingBeforeUpdateSqliteConnection extends SqliteConnection
{
    public ?string $deleteOnceKey = null;

    public function execute(
        string $sql,
        array $bindings = [],
    ): int {
        if (
            $this->deleteOnceKey !== null
            && str_starts_with($sql, 'UPDATE')
        ) {
            parent::execute('DELETE FROM notification_claims WHERE once_key = ?', [$this->deleteOnceKey]);
            $this->deleteOnceKey = null;
        }

        return parent::execute($sql, $bindings);
    }
}

/**
 * Run the callback with a database that has the claims table and a clock, and always dispose of the database.
 *
 * @param callable(SqliteTestDatabase, FakeClock): mixed $callback
 */
function withSqliteClaims(
    string $kind,
    callable $callback,
): void {
    SqliteTestDatabase::using($kind, function (SqliteTestDatabase $database) use ($callback): void {
        ClaimsTable::create($database->connection, new SqliteGenerator(DatabaseTimezoneConfig::fromName('UTC')));

        $callback($database, ClaimsTable::clock());
    });
}

/**
 * Insert claims for other keys straight into the table, with the given claim time.
 */
function insertSqliteClaims(
    ConnectionInterface $connection,
    int $count,
    string $claimedAt,
): void {
    for ($number = 1; $number <= $count; $number++) {
        $connection->execute(
            'INSERT INTO notification_claims (id, once_key, notifiable_type, notifiable_id, channel, claimed_at) '
            . 'VALUES (?, ?, ?, ?, ?, ?)',
            ["old-$claimedAt-$number", "old:$number", 'user', '1', 'mail', $claimedAt],
        );
    }
}

it('claims a key once per notifiable and channel', function (string $kind): void {
    withSqliteClaims($kind, function (SqliteTestDatabase $database, FakeClock $clock): void {
        $store = ClaimsTable::store($database->connection, $clock);
        $notifiable = new ClaimNotifiable();

        expect($store->claim('order-shipped:42', $notifiable, 'mail'))->toBeTrue()
            ->and($store->claim('order-shipped:42', $notifiable, 'mail'))->toBeFalse()
            ->and($database->connection->query('SELECT id FROM notification_claims'))->toHaveCount(1);
    });
})->with('claim sqlite kinds');

it('keeps claims with different keys, notifiables and channels apart', function (string $kind): void {
    withSqliteClaims($kind, function (SqliteTestDatabase $database, FakeClock $clock): void {
        $store = ClaimsTable::store($database->connection, $clock);
        $notifiable = new ClaimNotifiable('a', 'bc');

        expect($store->claim('order-shipped:42', $notifiable, 'mail'))->toBeTrue()
            ->and($store->claim('order-shipped:43', $notifiable, 'mail'))->toBeTrue()
            ->and($store->claim('Order-Shipped:42', $notifiable, 'mail'))->toBeTrue()
            ->and($store->claim('order-shipped:42', $notifiable, 'database'))->toBeTrue()
            ->and($store->claim('order-shipped:42', new ClaimNotifiable('b', 'bc'), 'mail'))->toBeTrue()
            ->and($store->claim('order-shipped:42', new ClaimNotifiable('a', 'bd'), 'mail'))->toBeTrue()
            ->and($store->claim('order-shipped:42', new ClaimNotifiable('ca', 'b'), 'mail'))->toBeTrue()
            ->and($database->connection->query('SELECT id FROM notification_claims'))->toHaveCount(7);
    });
})->with('claim sqlite kinds');

it('does nothing when a claim that does not exist is released', function (string $kind): void {
    withSqliteClaims($kind, function (SqliteTestDatabase $database, FakeClock $clock): void {
        $store = ClaimsTable::store($database->connection, $clock);
        $notifiable = new ClaimNotifiable();

        $store->claim('order-shipped:42', $notifiable, 'mail');
        $store->release('order-shipped:43', $notifiable, 'mail');

        expect($database->connection->query('SELECT id FROM notification_claims'))->toHaveCount(1)
            ->and($store->claim('order-shipped:42', $notifiable, 'mail'))->toBeFalse();
    });
})->with('claim sqlite kinds');

it('keeps a claim for the configured number of days and allows a new one after that', function (string $kind): void {
    withSqliteClaims($kind, function (SqliteTestDatabase $database, FakeClock $clock): void {
        $store = ClaimsTable::store($database->connection, $clock, retentionDays: 3);
        $notifiable = new ClaimNotifiable();

        $store->claim('order-shipped:42', $notifiable, 'mail');

        $clock->travel('+3 days');
        $keptForExactlyThreeDays = $store->claim('order-shipped:42', $notifiable, 'mail');

        $clock->travel('+1 second');
        $keptLongerThanThreeDays = $store->claim('order-shipped:42', $notifiable, 'mail');

        expect($keptForExactlyThreeDays)->toBeFalse()
            ->and($keptLongerThanThreeDays)->toBeTrue()
            ->and($store->claim('order-shipped:42', $notifiable, 'mail'))->toBeFalse()
            ->and($database->connection->query('SELECT id FROM notification_claims'))->toHaveCount(1);
    });
})->with('claim sqlite kinds');

it('renews an expired claim that was not cleaned up yet', function (string $kind): void {
    withSqliteClaims($kind, function (SqliteTestDatabase $database, FakeClock $clock): void {
        $store = ClaimsTable::store($database->connection, $clock, retentionDays: 3);
        $notifiable = new ClaimNotifiable();

        $store->claim('order-shipped:42', $notifiable, 'mail');
        // Older than the claim under test, so the cleanup of 100 rows does not reach it
        insertSqliteClaims($database->connection, 100, '2026-02-28 12:00:00');
        $clock->travel('+4 days');

        expect($store->claim('order-shipped:42', $notifiable, 'mail'))->toBeTrue()
            ->and($database->connection->query('SELECT claimed_at FROM notification_claims'))
            ->toBe([['claimed_at' => '2026-03-05 12:00:00']])
            ->and($store->claim('order-shipped:42', $notifiable, 'mail'))->toBeFalse();
    });
})->with('claim sqlite kinds');

it('claims again when another process deletes the expired claim while it is renewed', function (): void {
    $connection = new DeletingBeforeUpdateSqliteConnection(
        DatabaseConfig::fromArray(['driver' => 'sqlite', 'database' => ':memory:']),
    );
    ClaimsTable::create($connection, new SqliteGenerator(DatabaseTimezoneConfig::fromName('UTC')));
    $clock = ClaimsTable::clock();
    $store = ClaimsTable::store($connection, $clock, retentionDays: 3);
    $notifiable = new ClaimNotifiable();

    $store->claim('order-shipped:42', $notifiable, 'mail');
    insertSqliteClaims($connection, 100, '2026-02-28 12:00:00');
    $clock->travel('+4 days');
    $connection->deleteOnceKey = 'order-shipped:42';

    expect($store->claim('order-shipped:42', $notifiable, 'mail'))->toBeTrue()
        ->and($connection->query('SELECT claimed_at FROM notification_claims'))
        ->toBe([['claimed_at' => '2026-03-05 12:00:00']]);
});

it('deletes at most 100 expired claims with each new claim', function (string $kind): void {
    withSqliteClaims($kind, function (SqliteTestDatabase $database, FakeClock $clock): void {
        $store = ClaimsTable::store($database->connection, $clock, retentionDays: 3);
        insertSqliteClaims($database->connection, 101, '2026-02-01 12:00:00');

        $store->claim('order-shipped:42', new ClaimNotifiable(), 'mail');

        expect($database->connection->query('SELECT claimed_at FROM notification_claims ORDER BY claimed_at'))
            ->toBe([['claimed_at' => '2026-02-01 12:00:00'], ['claimed_at' => '2026-03-01 12:00:00']]);
    });
})->with('claim sqlite kinds');

it('keeps claims forever and deletes none when the retention is null', function (string $kind): void {
    withSqliteClaims($kind, function (SqliteTestDatabase $database, FakeClock $clock): void {
        $store = ClaimsTable::store($database->connection, $clock, retentionDays: null);
        $notifiable = new ClaimNotifiable();
        insertSqliteClaims($database->connection, 3, '2000-01-01 00:00:00');

        $store->claim('order-shipped:42', $notifiable, 'mail');
        $clock->travel('+50 years');

        expect($store->claim('order-shipped:42', $notifiable, 'mail'))->toBeFalse()
            ->and($database->connection->query('SELECT id FROM notification_claims'))->toHaveCount(4);
    });
})->with('claim sqlite kinds');

it('stores the claim time in the database timezone', function (string $kind): void {
    withSqliteClaims($kind, function (SqliteTestDatabase $database): void {
        $clock = new FakeClock('2026-03-01 12:00:00 UTC');
        $store = ClaimsTable::store($database->connection, $clock, retentionDays: 3, timezone: 'Asia/Tokyo');
        $notifiable = new ClaimNotifiable();

        $store->claim('order-shipped:42', $notifiable, 'mail');
        $clock->travel('+3 days');

        expect($database->connection->query('SELECT claimed_at FROM notification_claims'))
            ->toBe([['claimed_at' => '2026-03-01 21:00:00']])
            ->and($store->claim('order-shipped:42', $notifiable, 'mail'))->toBeFalse()
            ->and($database->connection->query('SELECT claimed_at FROM notification_claims'))
            ->toBe([['claimed_at' => '2026-03-01 21:00:00']]);
    });
})->with('claim sqlite kinds');

it('can claim again after a release', function (string $kind): void {
    withSqliteClaims($kind, function (SqliteTestDatabase $database, FakeClock $clock): void {
        $store = ClaimsTable::store($database->connection, $clock);
        $notifiable = new ClaimNotifiable();

        $store->claim('order-shipped:42', $notifiable, 'mail');
        $store->release('order-shipped:42', $notifiable, 'mail');

        expect($database->connection->query('SELECT id FROM notification_claims'))->toBeEmpty()
            ->and($store->claim('order-shipped:42', $notifiable, 'mail'))->toBeTrue();
    });
})->with('claim sqlite kinds');
