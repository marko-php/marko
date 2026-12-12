<?php

declare(strict_types=1);

namespace Marko\Notification\Database\Tests\Integration\MySql;

use Marko\Database\MySql\Connection\MySqlConnection;
use Marko\Database\MySql\Sql\MySqlGenerator;
use Marko\Database\MySql\Tests\Fixtures\IntegrationDatabase;
use Marko\Notification\Database\Tests\Fixtures\ClaimNotifiable;
use Marko\Notification\Database\Tests\Fixtures\ClaimsTable;

/*
 * DatabaseNotificationClaimStore against a real MySQL server, through its INSERT ... ON DUPLICATE KEY UPDATE
 * insert; CI also runs this directory against MariaDB. The notification_claims table is built from the
 * NotificationClaim entity through MySqlGenerator, as db:migrate builds it. Settings come from the database-mysql
 * IntegrationDatabase fixture (MARKO_TEST_MYSQL_*); the tests skip without MARKO_TEST_MYSQL_HOST and fail instead
 * with MARKO_INTEGRATION_REQUIRED set. The tests create and drop the notification_claims table.
 */

pest()->group('integration-services');

beforeEach(function (): void {
    $config = IntegrationDatabase::config();

    if ($config === null) {
        $this->markTestSkipped(IntegrationDatabase::SKIP_REASON);
    }

    $this->config = $config;
    $this->connection = new MySqlConnection($config);
    ClaimsTable::drop($this->connection);
    ClaimsTable::create($this->connection, new MySqlGenerator());
    $this->clock = ClaimsTable::clock();
    $this->store = ClaimsTable::store($this->connection, $this->clock);
});

afterEach(function (): void {
    if (isset($this->connection)) {
        ClaimsTable::drop($this->connection);
        $this->connection->disconnect();
    }
});

describe('DatabaseNotificationClaimStore on MySQL', function (): void {
    it('claims a key once across two connections', function (): void {
        $other = new MySqlConnection($this->config);
        $otherStore = ClaimsTable::store($other, $this->clock);
        $notifiable = new ClaimNotifiable();

        $first = $this->store->claim('order-shipped:42', $notifiable, 'mail');
        $second = $otherStore->claim('order-shipped:42', $notifiable, 'mail');
        $other->disconnect();

        expect($first)->toBeTrue()
            ->and($second)->toBeFalse()
            ->and($this->connection->query('SELECT id FROM notification_claims'))->toHaveCount(1);
    });

    it('leaves an open transaction usable when the key is already claimed', function (): void {
        $notifiable = new ClaimNotifiable();
        $this->store->claim('order-shipped:42', $notifiable, 'mail');

        $this->connection->beginTransaction();
        $refused = $this->store->claim('order-shipped:42', $notifiable, 'mail');
        $count = $this->connection->query('SELECT COUNT(*) AS total FROM notification_claims');
        $this->connection->commit();

        expect($refused)->toBeFalse()
            ->and((int) $count[0]['total'])->toBe(1)
            ->and($this->connection->inTransaction())->toBeFalse();
    });

    it('keeps the first claim time when a claim is refused', function (): void {
        $notifiable = new ClaimNotifiable();
        $this->store->claim('order-shipped:42', $notifiable, 'mail');
        $this->clock->travel('+1 hour');

        $refused = $this->store->claim('order-shipped:42', $notifiable, 'mail');

        expect($refused)->toBeFalse()
            ->and($this->connection->query('SELECT claimed_at FROM notification_claims'))
            ->toBe([['claimed_at' => ClaimsTable::START]]);
    });

    it('renews an expired claim and deletes a batch of expired ones', function (): void {
        $store = ClaimsTable::store($this->connection, $this->clock, retentionDays: 3);
        $notifiable = new ClaimNotifiable();
        $store->claim('order-shipped:42', $notifiable, 'mail');

        // Older than the claim under test, so the cleanup of 100 rows does not reach it
        for ($number = 1; $number <= 101; $number++) {
            $this->connection->execute(
                'INSERT INTO notification_claims (id, once_key, notifiable_type, notifiable_id, channel, claimed_at) '
                . 'VALUES (?, ?, ?, ?, ?, ?)',
                ["old-$number", "old:$number", 'user', '1', 'mail', '2026-02-28 12:00:00'],
            );
        }

        $this->clock->travel('+4 days');

        $renewed = $store->claim('order-shipped:42', $notifiable, 'mail');
        $rows = $this->connection->query('SELECT claimed_at FROM notification_claims ORDER BY claimed_at');

        expect($renewed)->toBeTrue()
            ->and($rows)->toBe([['claimed_at' => '2026-02-28 12:00:00'], ['claimed_at' => '2026-03-05 12:00:00']])
            ->and($store->claim('order-shipped:42', $notifiable, 'mail'))->toBeFalse();
    });

    it('keeps keys that differ only in case apart', function (): void {
        $notifiable = new ClaimNotifiable();

        expect($this->store->claim('order-shipped:42', $notifiable, 'mail'))->toBeTrue()
            ->and($this->store->claim('Order-Shipped:42', $notifiable, 'mail'))->toBeTrue()
            ->and($this->store->claim('order-shipped:42', $notifiable, 'mail'))->toBeFalse()
            ->and($this->connection->query('SELECT id FROM notification_claims'))->toHaveCount(2);
    });
});
