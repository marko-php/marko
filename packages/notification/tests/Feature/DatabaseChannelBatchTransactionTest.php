<?php

declare(strict_types=1);

namespace Marko\Notification\Tests\Feature;

use Marko\Database\Config\DatabaseTimezoneConfig;
use Marko\Database\Sqlite\Tests\Fixtures\SqliteTestDatabase;
use Marko\Mail\Message;
use Marko\Notification\Channel\DatabaseChannel;
use Marko\Notification\Contracts\NotifiableInterface;
use Marko\Notification\Contracts\NotificationInterface;
use Marko\Notification\Exceptions\ChannelException;
use Marko\Notification\Tests\Fixtures\StoredNotifiable;
use Marko\Testing\Fake\FakeClock;
use RuntimeException;

/*
 * A batch of 501 recipients is two INSERT statements (500 rows, then 1). The notification fails in
 * toDatabase() for the last recipient, so the second statement never runs after the first one did.
 */

const DATABASE_CHANNEL_BATCH_SIZE = 501;

const DATABASE_CHANNEL_BATCH_FAILURE = 'toDatabase() failed for the last recipient';

readonly class DatabaseChannelBatchNotification implements NotificationInterface
{
    public function __construct(
        private ?int $failingRecipientId = null,
    ) {}

    /** @return array<string> */
    public function channels(
        NotifiableInterface $notifiable,
    ): array {
        return ['database'];
    }

    public function toMail(
        NotifiableInterface $notifiable,
    ): Message {
        return new Message();
    }

    /** @return array<string, mixed> */
    public function toDatabase(
        NotifiableInterface $notifiable,
    ): array {
        if ($notifiable->getNotifiableId() === $this->failingRecipientId) {
            throw new RuntimeException(DATABASE_CHANNEL_BATCH_FAILURE);
        }

        return ['message' => 'Hello'];
    }
}

/**
 * @return array<NotifiableInterface>
 */
function databaseChannelBatchRecipients(): array
{
    return array_map(
        fn (int $id): NotifiableInterface => new StoredNotifiable($id),
        range(1, DATABASE_CHANNEL_BATCH_SIZE),
    );
}

function databaseChannelBatchStoredRows(
    SqliteTestDatabase $database,
): int {
    return (int) $database->connection->query('SELECT COUNT(*) AS total FROM notifications')[0]['total'];
}

/**
 * @param callable(SqliteTestDatabase, DatabaseChannel): void $callback
 */
function databaseChannelBatchUsing(
    callable $callback,
): void {
    SqliteTestDatabase::using(
        SqliteTestDatabase::MEMORY,
        function (SqliteTestDatabase $database) use ($callback): void {
            $database->connection->execute(
                'CREATE TABLE notifications (id TEXT PRIMARY KEY, type TEXT NOT NULL, '
                . 'notifiable_type TEXT NOT NULL, notifiable_id TEXT NOT NULL, data TEXT NOT NULL, '
                . 'read_at TEXT NULL, created_at TEXT NOT NULL)',
            );

            $callback(
                $database,
                new DatabaseChannel($database->connection, new FakeClock(), DatabaseTimezoneConfig::fromName('UTC')),
            );
        },
    );
}

it('stores nothing when a later chunk of a batch fails', function (): void {
    databaseChannelBatchUsing(function (SqliteTestDatabase $database, DatabaseChannel $channel): void {
        $failure = null;

        try {
            $channel->sendMany(
                databaseChannelBatchRecipients(),
                new DatabaseChannelBatchNotification(failingRecipientId: DATABASE_CHANNEL_BATCH_SIZE),
            );
        } catch (ChannelException $e) {
            $failure = $e;
        }

        expect($failure)->toBeInstanceOf(ChannelException::class)
            ->and($failure->getContext())->toContain(DATABASE_CHANNEL_BATCH_FAILURE)
            ->and(databaseChannelBatchStoredRows($database))->toBe(0);
    });
});

it('stores every recipient once when the failed batch is sent again', function (): void {
    databaseChannelBatchUsing(function (SqliteTestDatabase $database, DatabaseChannel $channel): void {
        try {
            $channel->sendMany(
                databaseChannelBatchRecipients(),
                new DatabaseChannelBatchNotification(failingRecipientId: DATABASE_CHANNEL_BATCH_SIZE),
            );
        } catch (ChannelException) {
            // The retry of the job sends the same batch again.
        }

        $channel->sendMany(databaseChannelBatchRecipients(), new DatabaseChannelBatchNotification());

        expect(databaseChannelBatchStoredRows($database))->toBe(DATABASE_CHANNEL_BATCH_SIZE);
    });
});
